# DHL tracker

Every 30 minutes (GitHub Actions) it reads unread emails whose subject contains "tracking number", pulls the DHL number out of the body, asks DHL for the delivery date and emails you the result. Standard library only.

## Setup
1. Create an app at https://developer.dhl.com with "Parcel DE Tracking (Post & Parcel Germany)" (default). That API also needs your DHL business tracking login (`DHL_APPNAME`, `DHL_APP_PASSWORD`) and an estimated-delivery right on that account; set `DHL_ZIP` to the recipient postcode for fuller data. To use "Shipment Tracking - Unified" instead, set the repository variable `DHL_API=unified` (only `DHL_API_KEY` is needed).
2. Add repository secrets: `DHL_API_KEY`, `DHL_APPNAME`, `DHL_APP_PASSWORD`, `DHL_ZIP`, `IMAP_HOST`, `IMAP_USER`, `IMAP_PASSWORD`, `SMTP_HOST`, `SMTP_USER`, `SMTP_PASSWORD`, `NOTIFY_TO`.
   For Gmail use `imap.gmail.com` / `smtp.gmail.com` with an app password.
3. Test: Actions > "DHL tracker" > Run workflow, entering `00340434267299354911`.

Processed emails are marked read, so each is answered once. Run locally with `python3 dhl-tracker/dhl_tracker.py --tracking-number <n>`.
