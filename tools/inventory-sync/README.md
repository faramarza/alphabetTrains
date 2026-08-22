# Weekly manufacturer inventory sync

Automates the weekly inventory update for Alphabet Trains: reads manufacturer
CSVs out of a mailbox and pushes quantity + in/out-of-stock into Magento.

**No Magento module.** Nothing is installed into `app/code`, there is no
`setup:upgrade`, and a Magento upgrade cannot break it. The script talks to
Magento's standard REST inventory endpoint from outside:

```
POST /rest/V1/inventory/source-items
```

Python 3.6+ standard library only - there is nothing to `pip install`.

Target: **Magento 2.4.7-p8 Open Source**, single stock source, ~2 manufacturers,
vendor SKUs matching store SKUs.

---

## What it does on a run

1. Opens the mailbox over IMAP and finds messages from the last 8 days.
2. Matches attachments to a manufacturer by sender / subject / filename.
3. Parses each CSV into `sku, quantity, status`, handling the usual vendor
   messiness: BOMs, `1,250` thousands separators, blank quantities, mixed
   column names, duplicate rows.
4. **Checks every SKU against the catalog.** SKUs that do not exist are listed
   in the report and skipped - no product is ever created.
5. Runs the guard rails (below). If one trips, nothing is written.
6. Writes stock in batches to Magento, then emails a summary.

## Guard rails

The failure mode that costs real money is a truncated or mis-exported vendor
file silently marking the catalog out of stock. Three checks prevent it:

| Guard | Meaning |
|---|---|
| `min_rows` | Refuse a file with implausibly few rows (truncated download). |
| `max_zero_pct` | Refuse a file where more than N% of rows are out of stock. |
| `max_missing_sku_pct` | Refuse a file where more than N% of SKUs are unknown - usually the wrong file or the wrong SKU column. |

A tripped guard blocks the write and emails you. `--force` overrides it
deliberately, and the report says plainly that it was overridden.

**Dry run is the default.** Nothing is ever written unless you pass `--apply`.

---

## Setup

### 1. Create a Magento integration token

Admin → **System → Extensions → Integrations → Add New Integration**

- Name: `Inventory Sync`
- **API** tab → Resource Access: *Custom*, and tick:
  - `Catalog → Inventory` (to write source items)
  - `Catalog → Products` (to validate SKUs)
- Save, then **Activate** and copy the **Access Token**.

Integration tokens do not expire, unlike admin tokens. Grant nothing beyond
those two resources - if the token leaks, it can only touch stock.

### 2. Put the files somewhere outside the web root

```bash
sudo mkdir -p /opt/inventory-sync /var/lib/inventory-sync
sudo cp inventory_sync.py config.example.json /opt/inventory-sync/
sudo mv /opt/inventory-sync/config.example.json /opt/inventory-sync/config.json
sudo chmod 600 /opt/inventory-sync/config.json
```

Do **not** place this under `pub/` - the config references secrets.

### 3. Secrets go in the environment, not the config

The config reads `"env:NAME"` values from the environment:

```bash
sudo tee /opt/inventory-sync/env >/dev/null <<'EOF'
MAGENTO_ACCESS_TOKEN=paste-the-integration-token
IMAP_USER=inventory@alphabettrains.com
IMAP_PASSWORD=paste-the-app-password
EOF
sudo chmod 600 /opt/inventory-sync/env
```

**Gmail:** basic IMAP passwords no longer work. Enable 2-Step Verification on
the mailbox account, then create an **App Password**
(myaccount.google.com → Security → App passwords) and use that as
`IMAP_PASSWORD`. Make a Gmail filter that labels the manufacturer mail
`Inventory` so the script only ever reads that label.

### 4. Fill in `config.json`

Set `magento.base_url`, the `imap` block, `notify.to`, and one `vendors` entry
per manufacturer. Each vendor entry lists **candidate column names** - you do
not have to know which one a vendor uses, list all the plausible ones:

```json
"columns": {
  "sku": ["SKU", "Item Number", "Part Number"],
  "qty": ["QTY", "Qty Available", "On Hand"],
  "status": ["Status", "Availability"]
}
```

Column matching ignores case, spaces and punctuation, so `Qty Available`,
`qty_available` and `QTY AVAILABLE` all match the same candidate.

`status_map` maps the vendor's wording to in/out of stock. Anything unmapped is
reported rather than guessed. If a row says in stock but has zero on hand, it is
set out of stock (`zero_qty_forces_out`).

---

## Running it

```bash
cd /opt/inventory-sync
set -a; . ./env; set +a

# 1. Parse a sample file with no Magento contact at all
./inventory_sync.py --config config.json --offline \
    --file ~/acme-week32.csv --vendor "Manufacturer A"

# 2. Dry run against the live catalog - validates SKUs, writes nothing
./inventory_sync.py --config config.json

# 3. For real
./inventory_sync.py --config config.json --apply
```

Exit codes: `0` clean, `1` no usable rows, `2` finished with warnings
(blocked guard, unknown SKUs, or rejected rows).

### Recommended rollout

Run it in **dry-run for two or three weekly cycles** and read the reports before
adding `--apply`. That is when you find out that a vendor renamed a column or
that 200 of their SKUs were never in your catalog - with nothing at stake.

### Cron

Once you trust it - manufacturers send weekly, so check a couple of times a day
and let the message-id state file skip anything already processed:

```cron
0 7,15 * * *  cd /opt/inventory-sync && set -a && . ./env && set +a && \
  ./inventory_sync.py --config config.json --apply \
  --report /var/log/inventory-sync-last.txt >> /var/log/inventory-sync.log 2>&1
```

Run it as the Magento file-system owner, not root.

### Indexers

Writing source items invalidates the `inventory` and `cataloginventory_stock`
indexers. If your indexers are on **Update by Schedule** (the normal production
setting) Magento's own cron picks the change up within a minute or two. Confirm
with `bin/magento indexer:show-mode`. Nothing extra to do if the store is
already running cron.

---

## Files

| File | Purpose |
|---|---|
| `inventory_sync.py` | The whole thing. Standard library only. |
| `config.example.json` | Template - copy to `config.json` and fill in. |
| `samples/` | Two sample vendor CSVs in different shapes, for testing. |

## Adding a third manufacturer

Add another object to `vendors`. No code change.

## Limits, deliberately

- Updates quantity and stock status only. It does not touch price, and it does
  not create, enable, or disable products.
- Single stock source (`default`). Multi-source would need a source per vendor.
- Unknown SKUs are reported, never created - a file with only qty and stock
  status does not carry enough data to build a product.
