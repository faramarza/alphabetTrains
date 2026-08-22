#!/usr/bin/env python3
"""
Weekly manufacturer inventory sync for Magento 2.4.x Open Source.

Reads manufacturer inventory CSVs out of a mailbox (IMAP), normalises them to
(sku, quantity, status) and pushes them to Magento's MSI bulk endpoint:

    POST /rest/V1/inventory/source-items

No Magento module, no code deployed into app/code, nothing to reinstall after a
Magento upgrade. Standard library only - no pip install required.

Safety model:
  * dry-run is the DEFAULT. Nothing is written unless --apply is passed.
  * SKUs are validated against the catalog before anything is written; SKUs that
    do not exist are reported, never created.
  * Guard rails abort the run if a vendor file looks truncated or would zero out
    an implausible share of the catalog (--force overrides).

Usage:
    ./inventory_sync.py --config config.json                 # dry run from mail
    ./inventory_sync.py --config config.json --apply         # write to Magento
    ./inventory_sync.py --config config.json --file acme.csv --vendor acme
    ./inventory_sync.py --config config.json --offline       # parse only, no API
"""

from __future__ import annotations

import argparse
import csv
import email
import email.header
import email.utils
import fnmatch
import imaplib
import io
import json
import os
import re
import smtplib
import sys
import time
import urllib.error
import urllib.parse
import urllib.request
from datetime import datetime, timedelta, timezone
from email.message import EmailMessage

DEFAULT_BATCH_SIZE = 100
DEFAULT_LOOKUP_CHUNK = 100
STATE_KEEP = 500


# --------------------------------------------------------------------------
# helpers
# --------------------------------------------------------------------------

def log(msg: str) -> None:
    print(f"[{datetime.now().strftime('%Y-%m-%d %H:%M:%S')}] {msg}", flush=True)


def normalise_key(value: str) -> str:
    """Fold a column header / status word down to comparable form."""
    return re.sub(r"[^a-z0-9]", "", str(value).strip().lower())


def resolve_secret(value):
    """Allow "env:VAR_NAME" anywhere a secret is expected."""
    if isinstance(value, str) and value.startswith("env:"):
        name = value[4:]
        resolved = os.environ.get(name)
        if resolved is None:
            raise SystemExit(f"Environment variable {name} is not set (referenced in config)")
        return resolved
    return value


def chunks(seq, size):
    for i in range(0, len(seq), size):
        yield seq[i:i + size]


def load_config(path: str) -> dict:
    with open(path, "r", encoding="utf-8") as fh:
        return json.load(fh)


def load_state(path: str) -> dict:
    if not path or not os.path.exists(path):
        return {"processed_message_ids": []}
    try:
        with open(path, "r", encoding="utf-8") as fh:
            return json.load(fh)
    except (OSError, ValueError):
        return {"processed_message_ids": []}


def save_state(path: str, state: dict) -> None:
    if not path:
        return
    state["processed_message_ids"] = state.get("processed_message_ids", [])[-STATE_KEEP:]
    tmp = f"{path}.tmp"
    with open(tmp, "w", encoding="utf-8") as fh:
        json.dump(state, fh, indent=2)
    os.replace(tmp, path)


# --------------------------------------------------------------------------
# Magento REST client
# --------------------------------------------------------------------------

class MagentoError(RuntimeError):
    def __init__(self, status, body):
        self.status = status
        self.body = body
        super().__init__(f"HTTP {status}: {body[:500]}")


class MagentoClient:
    def __init__(self, base_url: str, token: str, timeout: int = 60, retries: int = 3):
        self.base = base_url.rstrip("/")
        self.token = token
        self.timeout = timeout
        self.retries = retries

    def _request(self, method: str, path: str, payload=None):
        url = f"{self.base}/rest/V1/{path.lstrip('/')}"
        data = json.dumps(payload).encode("utf-8") if payload is not None else None
        last_error = None

        for attempt in range(self.retries):
            req = urllib.request.Request(url, data=data, method=method)
            req.add_header("Authorization", f"Bearer {self.token}")
            req.add_header("Content-Type", "application/json")
            req.add_header("Accept", "application/json")
            try:
                with urllib.request.urlopen(req, timeout=self.timeout) as resp:
                    body = resp.read().decode("utf-8", "replace")
                return json.loads(body) if body.strip() else None
            except urllib.error.HTTPError as exc:
                body = exc.read().decode("utf-8", "replace")
                # 4xx is a real answer from Magento - do not retry it.
                if exc.code < 500:
                    raise MagentoError(exc.code, body)
                last_error = MagentoError(exc.code, body)
            except (urllib.error.URLError, TimeoutError, OSError) as exc:
                last_error = MagentoError(0, str(exc))
            if attempt < self.retries - 1:
                time.sleep(2 ** attempt)
        raise last_error

    def known_skus(self, skus, chunk_size=DEFAULT_LOOKUP_CHUNK):
        """Return the subset of skus that actually exist in the catalog."""
        found = set()
        simple = [s for s in skus if "," not in s]
        awkward = [s for s in skus if "," in s]

        for group in chunks(sorted(simple), chunk_size):
            params = {
                "searchCriteria[filter_groups][0][filters][0][field]": "sku",
                "searchCriteria[filter_groups][0][filters][0][condition_type]": "in",
                "searchCriteria[filter_groups][0][filters][0][value]": ",".join(group),
                "searchCriteria[pageSize]": str(len(group)),
                "fields": "items[sku]",
            }
            result = self._request("GET", "products?" + urllib.parse.urlencode(params))
            for item in (result or {}).get("items", []):
                found.add(item["sku"])

        # SKUs containing a comma cannot go through an "in" filter.
        for sku in awkward:
            try:
                self._request("GET", f"products/{urllib.parse.quote(sku, safe='')}?fields=sku")
                found.add(sku)
            except MagentoError as exc:
                if exc.status != 404:
                    raise
        return found

    def save_source_items(self, items):
        return self._request("POST", "inventory/source-items", {"sourceItems": items})


def apply_batch(client: MagentoClient, items, failures):
    """Push a batch; on rejection, bisect so one bad row cannot sink the rest."""
    if not items:
        return 0
    try:
        client.save_source_items(items)
        return len(items)
    except MagentoError as exc:
        if len(items) == 1:
            failures.append((items[0]["sku"], str(exc)))
            return 0
        mid = len(items) // 2
        return (apply_batch(client, items[:mid], failures)
                + apply_batch(client, items[mid:], failures))


# --------------------------------------------------------------------------
# mail intake
# --------------------------------------------------------------------------

def match_vendor(vendors, from_header: str, subject: str, filename: str):
    for vendor in vendors:
        sender = vendor.get("from_contains", "").lower()
        if sender and sender not in (from_header or "").lower():
            continue
        subject_needle = vendor.get("subject_contains", "").lower()
        if subject_needle and subject_needle not in (subject or "").lower():
            continue
        pattern = vendor.get("attachment_pattern", "*.csv")
        if not fnmatch.fnmatch(filename.lower(), pattern.lower()):
            continue
        return vendor
    return None


def fetch_attachments(imap_cfg: dict, vendors, state: dict, since_days: int):
    """Yield (vendor, filename, raw_bytes, message_id) for unprocessed mail."""
    host = imap_cfg["host"]
    port = int(imap_cfg.get("port", 993))
    username = resolve_secret(imap_cfg["username"])
    password = resolve_secret(imap_cfg["password"])
    mailbox = imap_cfg.get("mailbox", "INBOX")

    seen_ids = set(state.get("processed_message_ids", []))
    since = (datetime.now(timezone.utc) - timedelta(days=since_days)).strftime("%d-%b-%Y")

    log(f"Connecting to {host}:{port} as {username}, mailbox {mailbox!r}, SINCE {since}")
    conn = imaplib.IMAP4_SSL(host, port)
    found = []
    try:
        conn.login(username, password)
        status, _ = conn.select(mailbox, readonly=not imap_cfg.get("mark_seen", False))
        if status != "OK":
            raise SystemExit(f"Cannot open mailbox {mailbox!r}")

        status, data = conn.search(None, f'(SINCE {since})')
        if status != "OK":
            raise SystemExit("IMAP search failed")
        message_nums = data[0].split()
        log(f"{len(message_nums)} message(s) in window")

        for num in message_nums:
            status, raw = conn.fetch(num, "(RFC822)")
            if status != "OK" or not raw or not isinstance(raw[0], tuple):
                continue
            msg = email.message_from_bytes(raw[0][1])
            message_id = msg.get("Message-ID", f"no-id-{num.decode()}")
            if message_id in seen_ids:
                continue
            from_header = str(email.header.make_header(
                email.header.decode_header(msg.get("From", ""))))
            subject = str(email.header.make_header(
                email.header.decode_header(msg.get("Subject", ""))))

            for part in msg.walk():
                filename = part.get_filename()
                if not filename:
                    continue
                filename = str(email.header.make_header(
                    email.header.decode_header(filename)))
                vendor = match_vendor(vendors, from_header, subject, filename)
                if not vendor:
                    continue
                payload = part.get_payload(decode=True)
                if not payload:
                    continue
                log(f"  matched {vendor['name']}: {filename} ({len(payload)} bytes) from {from_header}")
                found.append((vendor, filename, payload, message_id))
    finally:
        try:
            conn.close()
        except Exception:
            pass
        conn.logout()
    return found


# --------------------------------------------------------------------------
# CSV parsing
# --------------------------------------------------------------------------

def pick_column(header, candidates):
    index = {normalise_key(h): i for i, h in enumerate(header)}
    for candidate in candidates:
        key = normalise_key(candidate)
        if key in index:
            return index[key]
    return None


def parse_quantity(raw):
    text = str(raw or "").strip().replace(",", "")
    if text == "":
        return None
    match = re.search(r"-?\d+(?:\.\d+)?", text)
    if not match:
        return None
    return float(match.group(0))


def parse_vendor_csv(vendor: dict, raw: bytes, source_name: str):
    """Return (rows, problems). rows are dicts: sku, quantity, status, source."""
    encoding = vendor.get("encoding", "utf-8-sig")
    delimiter = vendor.get("delimiter", ",")
    skip_rows = int(vendor.get("skip_rows", 0))
    threshold = float(vendor.get("qty_threshold", 0))
    columns = vendor.get("columns", {})
    status_map = {normalise_key(k): int(v) for k, v in vendor.get("status_map", {}).items()}

    problems = []
    text = raw.decode(encoding, errors="replace")
    reader = csv.reader(io.StringIO(text), delimiter=delimiter)
    all_rows = [r for r in reader if any(str(c).strip() for c in r)]
    if len(all_rows) <= skip_rows:
        return [], [f"{source_name}: file has no data rows"]

    header = all_rows[skip_rows]
    body = all_rows[skip_rows + 1:]

    sku_idx = pick_column(header, columns.get("sku", ["sku"]))
    qty_idx = pick_column(header, columns.get("qty", ["qty", "quantity"]))
    status_idx = pick_column(header, columns.get("status", []))

    if sku_idx is None:
        return [], [f"{source_name}: no SKU column found. Header was: {header}"]
    if qty_idx is None and status_idx is None:
        return [], [f"{source_name}: no quantity or status column found. Header was: {header}"]

    rows = {}
    for line_no, raw_row in enumerate(body, start=skip_rows + 2):
        if sku_idx >= len(raw_row):
            problems.append(f"{source_name} line {line_no}: short row, skipped")
            continue
        sku = str(raw_row[sku_idx]).strip()
        if not sku:
            continue

        quantity = None
        if qty_idx is not None and qty_idx < len(raw_row):
            quantity = parse_quantity(raw_row[qty_idx])

        status = None
        if status_idx is not None and status_idx < len(raw_row):
            token = normalise_key(raw_row[status_idx])
            if token in status_map:
                status = status_map[token]
            elif token:
                problems.append(
                    f"{source_name} line {line_no}: unmapped status {raw_row[status_idx]!r} for {sku}")

        if quantity is None and status is None:
            problems.append(f"{source_name} line {line_no}: no usable qty/status for {sku}, skipped")
            continue
        if quantity is None:
            quantity = 0.0 if status == 0 else float(vendor.get("assumed_qty_when_in_stock", 0))
        if status is None:
            status = 1 if quantity > threshold else 0
        # A positive stock flag with no stock on hand is still out of stock.
        if status == 1 and quantity <= threshold and vendor.get("zero_qty_forces_out", True):
            status = 0

        if sku in rows and rows[sku]["quantity"] != quantity:
            problems.append(f"{source_name} line {line_no}: duplicate SKU {sku}, last value wins")
        rows[sku] = {
            "sku": sku,
            "quantity": quantity,
            "status": status,
            "source": source_name,
            "vendor": vendor["name"],
        }

    return list(rows.values()), problems


# --------------------------------------------------------------------------
# guard rails
# --------------------------------------------------------------------------

def check_guards(rows, guards: dict, label: str):
    """Return a list of blocking reasons; empty means the batch looks sane."""
    blocking = []
    min_rows = int(guards.get("min_rows", 0))
    max_zero_pct = float(guards.get("max_zero_pct", 100))

    if len(rows) < min_rows:
        blocking.append(
            f"{label}: only {len(rows)} rows, expected at least {min_rows} "
            f"- file looks truncated")
    if rows:
        zeroed = sum(1 for r in rows if r["status"] == 0)
        pct = 100.0 * zeroed / len(rows)
        if pct > max_zero_pct:
            blocking.append(
                f"{label}: {pct:.1f}% of rows are out of stock "
                f"(limit {max_zero_pct}%) - refusing to zero the catalog")
    return blocking


# --------------------------------------------------------------------------
# reporting
# --------------------------------------------------------------------------

def build_report(applied, rows, unknown, problems, blocking, failures, dry_run, forced=False):
    lines = []
    if blocking and not forced:
        mode = "BLOCKED (nothing written)"
    elif dry_run:
        mode = "DRY RUN (nothing written)"
    else:
        mode = "APPLIED"
    lines.append(f"Magento inventory sync - {mode}")
    lines.append(datetime.now().strftime("%Y-%m-%d %H:%M:%S"))
    lines.append("")

    by_vendor = {}
    for row in rows:
        by_vendor.setdefault(row["vendor"], []).append(row)
    for vendor, vendor_rows in sorted(by_vendor.items()):
        out_of_stock = sum(1 for r in vendor_rows if r["status"] == 0)
        lines.append(f"{vendor}: {len(vendor_rows)} rows, "
                     f"{len(vendor_rows) - out_of_stock} in stock, {out_of_stock} out of stock")
    lines.append("")
    lines.append(f"Rows parsed          : {len(rows)}")
    lines.append(f"Unknown SKUs (skipped): {len(unknown)}")
    lines.append(f"Rows written         : {applied}")
    lines.append(f"Rows rejected        : {len(failures)}")

    if blocking:
        lines.append("")
        if forced:
            lines.append("Guard rail tripped, but --force was given - data WAS written anyway:")
        else:
            lines.append("BLOCKED - guard rail tripped, nothing was written:")
        lines.extend(f"  ! {reason}" for reason in blocking)

    if unknown:
        lines.append("")
        lines.append(f"Unknown SKUs - not in the catalog, no product was created ({len(unknown)}):")
        shown = sorted(unknown)[:50]
        lines.extend(f"  - {sku}" for sku in shown)
        if len(unknown) > len(shown):
            lines.append(f"  ... and {len(unknown) - len(shown)} more")

    if failures:
        lines.append("")
        lines.append("Rejected by Magento:")
        for sku, err in failures[:25]:
            lines.append(f"  - {sku}: {err}")
        if len(failures) > 25:
            lines.append(f"  ... and {len(failures) - 25} more")

    if problems:
        lines.append("")
        lines.append(f"File problems ({len(problems)}):")
        for problem in problems[:50]:
            lines.append(f"  - {problem}")
        if len(problems) > 50:
            lines.append(f"  ... and {len(problems) - 50} more")

    return "\n".join(lines)


def send_report(notify_cfg: dict, subject: str, body: str) -> None:
    if not notify_cfg or not notify_cfg.get("to"):
        return
    msg = EmailMessage()
    msg["Subject"] = subject
    msg["From"] = notify_cfg.get("from", notify_cfg["to"][0])
    msg["To"] = ", ".join(notify_cfg["to"])
    msg.set_content(body)
    host = notify_cfg.get("smtp_host", "localhost")
    port = int(notify_cfg.get("smtp_port", 25))
    try:
        if notify_cfg.get("use_ssl"):
            server = smtplib.SMTP_SSL(host, port, timeout=30)
        else:
            server = smtplib.SMTP(host, port, timeout=30)
            if notify_cfg.get("use_tls"):
                server.starttls()
        with server:
            if notify_cfg.get("username"):
                server.login(resolve_secret(notify_cfg["username"]),
                             resolve_secret(notify_cfg["password"]))
            server.send_message(msg)
        log(f"Report emailed to {msg['To']}")
    except Exception as exc:  # a failed report must not fail the sync
        log(f"WARNING: could not send report email: {exc}")


# --------------------------------------------------------------------------
# main
# --------------------------------------------------------------------------

def main(argv=None) -> int:
    parser = argparse.ArgumentParser(description="Magento manufacturer inventory sync")
    parser.add_argument("--config", required=True, help="path to config.json")
    parser.add_argument("--apply", action="store_true",
                        help="actually write to Magento (default is a dry run)")
    parser.add_argument("--offline", action="store_true",
                        help="parse and report only, never contact Magento")
    parser.add_argument("--file", help="parse a local CSV instead of reading mail")
    parser.add_argument("--vendor", help="vendor name to use with --file")
    parser.add_argument("--since-days", type=int,
                        help="how far back to search the mailbox (default from config)")
    parser.add_argument("--report", help="also write the report to this path")
    parser.add_argument("--force", action="store_true",
                        help="apply even if a guard rail trips (use deliberately)")
    args = parser.parse_args(argv)

    config = load_config(args.config)
    vendors = config.get("vendors", [])
    if not vendors:
        raise SystemExit("No vendors configured")

    state_path = config.get("state_file", "")
    state = load_state(state_path)

    # ---- intake -----------------------------------------------------------
    attachments = []
    if args.file:
        vendor = next((v for v in vendors if v["name"].lower() == (args.vendor or "").lower()), None)
        if not vendor:
            raise SystemExit(f"--vendor must name one of: {', '.join(v['name'] for v in vendors)}")
        with open(args.file, "rb") as fh:
            attachments.append((vendor, os.path.basename(args.file), fh.read(), None))
    else:
        imap_cfg = config.get("imap")
        if not imap_cfg:
            raise SystemExit("No imap section in config and no --file given")
        since_days = args.since_days or int(imap_cfg.get("search_days", 8))
        attachments = fetch_attachments(imap_cfg, vendors, state, since_days)

    if not attachments:
        log("No new inventory files found. Nothing to do.")
        return 0

    # ---- parse ------------------------------------------------------------
    rows, problems, blocking = [], [], []
    guards = config.get("guards", {})
    for vendor, filename, raw, message_id in attachments:
        parsed, file_problems = parse_vendor_csv(vendor, raw, filename)
        problems.extend(file_problems)
        vendor_guards = dict(guards)
        vendor_guards.update(vendor.get("guards", {}))
        blocking.extend(check_guards(parsed, vendor_guards, f"{vendor['name']}/{filename}"))
        rows.extend(parsed)
        log(f"{vendor['name']}/{filename}: {len(parsed)} rows parsed, "
            f"{len(file_problems)} problem(s)")
        if message_id:
            state.setdefault("processed_message_ids", []).append(message_id)

    if not rows:
        report = build_report(0, rows, set(), problems, blocking, [], True, args.force)
        log(report)
        send_report(config.get("notify"), "Magento inventory sync: no usable rows", report)
        return 1

    # ---- validate + write -------------------------------------------------
    unknown, failures, applied = set(), [], 0
    dry_run = not args.apply or args.offline

    if not args.offline:
        magento_cfg = config["magento"]
        client = MagentoClient(
            magento_cfg["base_url"],
            resolve_secret(magento_cfg["access_token"]),
            timeout=int(magento_cfg.get("timeout", 60)),
        )
        source_code = magento_cfg.get("source_code", "default")
        batch_size = int(magento_cfg.get("batch_size", DEFAULT_BATCH_SIZE))

        log(f"Validating {len(rows)} SKUs against the catalog...")
        all_skus = [r["sku"] for r in rows]
        known = client.known_skus(all_skus, int(magento_cfg.get("lookup_chunk", DEFAULT_LOOKUP_CHUNK)))
        unknown = set(all_skus) - known
        log(f"{len(known)} known, {len(unknown)} unknown")

        max_missing_pct = float(guards.get("max_missing_sku_pct", 100))
        missing_pct = 100.0 * len(unknown) / len(all_skus)
        if missing_pct > max_missing_pct:
            blocking.append(
                f"{missing_pct:.1f}% of SKUs are unknown to the catalog "
                f"(limit {max_missing_pct}%) - wrong file or wrong SKU column?")

        writable = [
            {"sku": r["sku"], "source_code": source_code,
             "quantity": r["quantity"], "status": r["status"]}
            for r in rows if r["sku"] in known
        ]

        if blocking and not args.force:
            log("Guard rail tripped - not writing. Re-run with --force to override.")
        elif dry_run:
            log(f"DRY RUN: would write {len(writable)} source items. "
                f"Re-run with --apply to write.")
        else:
            log(f"Writing {len(writable)} source items in batches of {batch_size}...")
            for batch in chunks(writable, batch_size):
                applied += apply_batch(client, batch, failures)
            log(f"Wrote {applied} source items, {len(failures)} rejected")

    # ---- report -----------------------------------------------------------
    report = build_report(applied, rows, unknown, problems, blocking, failures,
                          dry_run, args.force)
    print()
    print(report)

    if args.report:
        with open(args.report, "w", encoding="utf-8") as fh:
            fh.write(report + "\n")

    if args.apply and not args.offline and not (blocking and not args.force):
        save_state(state_path, state)

    if blocking and not args.force:
        status_word = "BLOCKED"
    elif dry_run:
        status_word = "dry run"
    else:
        status_word = f"{applied} updated"
    send_report(config.get("notify"),
                f"Magento inventory sync: {status_word}", report)

    return 2 if (blocking or failures) else 0


if __name__ == "__main__":
    sys.exit(main())
