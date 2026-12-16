# DHL tracker

Every 30 minutes (GitHub Actions) it reads unread emails whose subject contains "tracking number", pulls the DHL number out of the body, asks DHL for the delivery date and emails you the result. Standard library only.

## Setup
1. Get a free API key at https://developer.dhl.com (Shipment Tracking - Unified).
2. Add repository secrets: `DHL_API_KEY`, `IMAP_HOST`, `IMAP_USER`, `IMAP_PASSWORD`, `SMTP_HOST`, `SMTP_USER`, `SMTP_PASSWORD`, `NOTIFY_TO`.
   For Gmail use `imap.gmail.com` / `smtp.gmail.com` with an app password.
3. Test: Actions > "DHL tracker" > Run workflow, entering `00340434267299354911`.

Processed emails are marked read, so each is answered once. Run locally with `python3 dhl-tracker/dhl_tracker.py --tracking-number <n>`.
