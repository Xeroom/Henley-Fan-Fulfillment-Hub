# DHL tracker

Every 30 minutes (GitHub Actions) it reads unread Gmail messages whose subject contains "tracking number", pulls the DHL number out of the body, asks DHL for the delivery date and emails you the result. Standard library only.

## Setup
1. Create an app at https://developer.dhl.com with "Parcel DE Tracking (Post & Parcel Germany)" (default). That API also needs your DHL business tracking login (`DHL_APPNAME`, `DHL_APP_PASSWORD`) and an estimated-delivery right on that account; set `DHL_ZIP` to the recipient postcode for fuller data. To use "Shipment Tracking - Unified" instead, set the repository variable `DHL_API=unified` (only `DHL_API_KEY` is needed).
2. Add repository secrets: `DHL_API_KEY`, `DHL_APPNAME`, `DHL_APP_PASSWORD`, `DHL_ZIP`, `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET`, `GOOGLE_REFRESH_TOKEN`, `NOTIFY_TO`.
   Gmail OAuth: in Google Cloud Console create a project, enable the Gmail API, configure the consent screen (Google Workspace: choose user type "Internal", which needs no verification and tokens do not expire; personal Gmail: publish to "In production" or refresh tokens expire after 7 days), and create an OAuth client of type "Desktop app" with redirect `http://localhost:8765`. Then run `GOOGLE_CLIENT_ID=... GOOGLE_CLIENT_SECRET=... python3 dhl-tracker/get_gmail_token.py` locally and sign in to get the refresh token. Scopes: `gmail.modify` (mark read) and `gmail.send`.
3. Test: Actions > "DHL tracker" > Run workflow, entering `00340434267299354911`.

Processed emails are marked read, so each is answered once. Run locally with `python3 dhl-tracker/dhl_tracker.py --tracking-number <n>`.
