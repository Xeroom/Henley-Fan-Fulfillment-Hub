#!/usr/bin/env python3
"""One-time helper: prints a Gmail OAuth refresh token for the tracker.

Run on your own computer: GOOGLE_CLIENT_ID=... GOOGLE_CLIENT_SECRET=... python3 get_gmail_token.py
Requires an OAuth client of type "Desktop app" with redirect http://localhost:8765.
"""
import http.server
import json
import os
import urllib.parse
import urllib.request
import webbrowser

PORT = 8765
REDIRECT = f"http://localhost:{PORT}"
SCOPES = "https://www.googleapis.com/auth/gmail.modify https://www.googleapis.com/auth/gmail.send"
CLIENT_ID = os.environ["GOOGLE_CLIENT_ID"]
CLIENT_SECRET = os.environ["GOOGLE_CLIENT_SECRET"]


class Handler(http.server.BaseHTTPRequestHandler):
    code = None

    def do_GET(self):
        Handler.code = urllib.parse.parse_qs(urllib.parse.urlparse(self.path).query).get("code", [None])[0]
        self.send_response(200)
        self.end_headers()
        self.wfile.write(b"Done - you can close this tab.")

    def log_message(self, *args):
        pass


auth_url = "https://accounts.google.com/o/oauth2/v2/auth?" + urllib.parse.urlencode({
    "client_id": CLIENT_ID, "redirect_uri": REDIRECT, "response_type": "code",
    "scope": SCOPES, "access_type": "offline", "prompt": "consent",
})
print("Opening browser; if nothing opens, visit:\n" + auth_url)
webbrowser.open(auth_url)
http.server.HTTPServer(("localhost", PORT), Handler).handle_request()

form = urllib.parse.urlencode({
    "code": Handler.code, "client_id": CLIENT_ID, "client_secret": CLIENT_SECRET,
    "redirect_uri": REDIRECT, "grant_type": "authorization_code",
}).encode()
with urllib.request.urlopen("https://oauth2.googleapis.com/token", data=form) as resp:
    print("\nGOOGLE_REFRESH_TOKEN =", json.load(resp)["refresh_token"])
