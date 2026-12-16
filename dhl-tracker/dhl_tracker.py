#!/usr/bin/env python3
"""Reads CasaFan tracking emails, looks the DHL delivery date up and emails it back.

Config (environment variables):
  IMAP_HOST, IMAP_USER, IMAP_PASSWORD   mailbox that receives the CasaFan emails
  SMTP_HOST, SMTP_USER, SMTP_PASSWORD   outgoing mail (SMTP_PORT default 587, STARTTLS)
  NOTIFY_TO                             who gets the delivery date
  DHL_API_KEY                           key from developer.dhl.com
  DHL_API                               "parcel_de" (default) or "unified" (Shipment Tracking - Unified)
  DHL_APPNAME, DHL_APP_PASSWORD         DHL business tracking login (parcel_de only)
  DHL_ZIP                               recipient postcode (parcel_de, optional)
  SUBJECT_FILTER                        default "tracking number"
Usage: dhl_tracker.py [--tracking-number N]   (the flag skips IMAP and just looks one up)
"""
import argparse
import email
import imaplib
import json
import os
import re
import smtplib
import sys
import xml.etree.ElementTree as ET
import urllib.error
import urllib.parse
import urllib.request
from email.header import decode_header, make_header
from email.message import EmailMessage

TRACKING_RE = re.compile(r"\b(\d{20}|\d{12,14}|[A-Z]{2}\d{9}[A-Z]{2})\b")
PARCEL_DE_URL = "https://api-eu.dhl.com/parcel/de/tracking/v0/shipments"
DHL_URL = "https://api-eu.dhl.com/track/shipments?trackingNumber={}"


def env(name, default=None, required=True):
    value = os.environ.get(name, default)
    if required and not value:
        sys.exit(f"Missing environment variable {name}")
    return value


def lookup_parcel_de(tracking_number):
    xml = (
        f'<?xml version="1.0" encoding="UTF-8"?><data appname="{env("DHL_APPNAME")}" '
        f'password="{env("DHL_APP_PASSWORD")}" request="d-get-piece-detail" language-code="en" '
        f'piece-code="{tracking_number}" zip-code="{env("DHL_ZIP", "", False)}"/>'
    )
    url = PARCEL_DE_URL + "?" + urllib.parse.urlencode({"xml": xml})
    req = urllib.request.Request(url, headers={"DHL-API-Key": env("DHL_API_KEY")})
    with urllib.request.urlopen(req, timeout=30) as resp:
        root = ET.fromstring(resp.read())
    if root.get("code") not in (None, "0"):
        return {"found": False}
    shipment = next((e for e in root.iter("data") if e.get("name") == "piece-shipment"), None)
    if shipment is None:
        return {"found": False}
    attrs = shipment.attrib
    events = [e.attrib for e in shipment.iter("data") if e.get("name") == "piece-event"]
    last = events[-1] if events else {}
    estimated = next((v for k, v in attrs.items() if "estimated" in k and v), None)
    return {
        "found": True,
        "status": attrs.get("short-status") or attrs.get("status") or last.get("event-status") or "Unknown",
        "status_time": attrs.get("status-timestamp") or last.get("event-timestamp"),
        "estimated": estimated or attrs.get("delivery-date"),
        "remark": "",
        "delivered": attrs.get("delivery-event-flag") == "1",
    }


def lookup_dhl(tracking_number):
    if env("DHL_API", "parcel_de", False) == "parcel_de":
        return lookup_parcel_de(tracking_number)
    req = urllib.request.Request(
        DHL_URL.format(tracking_number),
        headers={"DHL-API-Key": env("DHL_API_KEY"), "Accept": "application/json"},
    )
    try:
        with urllib.request.urlopen(req, timeout=30) as resp:
            data = json.load(resp)
    except urllib.error.HTTPError as err:
        if err.code == 404:
            return {"found": False}
        raise
    shipment = (data.get("shipments") or [{}])[0]
    status = shipment.get("status") or {}
    window = shipment.get("estimatedDeliveryTimeFrame") or {}
    return {
        "found": True,
        "status": status.get("description") or status.get("status") or "Unknown",
        "status_time": status.get("timestamp"),
        "estimated": shipment.get("estimatedTimeOfDelivery")
        or window.get("estimatedThrough")
        or window.get("estimatedFrom"),
        "remark": shipment.get("estimatedTimeOfDeliveryRemark") or "",
        "delivered": (status.get("statusCode") or "").lower() == "delivered",
    }


def format_report(tracking_number, info):
    link = f"https://www.dhl.de/en/privatkunden/pakete-empfangen/verfolgen.html?piececode={tracking_number}"
    lines = [f"DHL tracking number: {tracking_number}"]
    if not info["found"]:
        lines.append("DHL has no data for this number yet (it is often live a few hours after dispatch).")
    else:
        if info["delivered"]:
            lines.append(f"Delivered: {info['status_time'] or 'date not given'}")
        elif info["estimated"]:
            lines.append(f"Estimated delivery: {info['estimated']}")
        else:
            lines.append("Estimated delivery: not available yet")
        lines.append(f"Status: {info['status']} ({info['status_time'] or 'n/a'})")
        if info["remark"]:
            lines.append(info["remark"])
    lines.append(f"Track online: {link}")
    return "\n".join(lines)


def send_mail(subject, body):
    msg = EmailMessage()
    msg["From"] = env("SMTP_USER")
    msg["To"] = env("NOTIFY_TO")
    msg["Subject"] = subject
    msg.set_content(body)
    with smtplib.SMTP(env("SMTP_HOST"), int(env("SMTP_PORT", "587", False))) as smtp:
        smtp.starttls()
        smtp.login(env("SMTP_USER"), env("SMTP_PASSWORD"))
        smtp.send_message(msg)


def message_text(msg):
    parts = []
    for part in msg.walk():
        if part.get_content_type() in ("text/plain", "text/html"):
            payload = part.get_payload(decode=True) or b""
            parts.append(payload.decode(part.get_content_charset() or "utf-8", "replace"))
    return "\n".join(parts)


def extract_tracking_number(text):
    # Prefer the number labelled in the body ("Trackingnummer lautet ..."), else any plausible number.
    match = re.search(r"Trackingnummer[^\d]{0,20}(\d{12,20})", text) or TRACKING_RE.search(text)
    return match.group(1) if match else None


def process_mailbox():
    subject_filter = env("SUBJECT_FILTER", "tracking number", False)
    imap = imaplib.IMAP4_SSL(env("IMAP_HOST"))
    imap.login(env("IMAP_USER"), env("IMAP_PASSWORD"))
    imap.select("INBOX")
    _, ids = imap.search(None, "UNSEEN", "SUBJECT", f'"{subject_filter}"')
    for num in ids[0].split():
        _, raw = imap.fetch(num, "(BODY.PEEK[])")
        msg = email.message_from_bytes(raw[0][1])
        subject = str(make_header(decode_header(msg.get("Subject", ""))))
        tracking_number = extract_tracking_number(message_text(msg))
        if not tracking_number:
            print(f"No tracking number in: {subject}")
            continue
        report = format_report(tracking_number, lookup_dhl(tracking_number))
        send_mail(f"DHL delivery date for {tracking_number}", f"From email: {subject}\n\n{report}")
        imap.store(num, "+FLAGS", "\\Seen")
        print(f"Sent delivery report for {tracking_number}")
    imap.logout()


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--tracking-number")
    args = parser.parse_args()
    if args.tracking_number:
        report = format_report(args.tracking_number, lookup_dhl(args.tracking_number))
        print(report)
        if os.environ.get("NOTIFY_TO") and os.environ.get("SMTP_HOST"):
            send_mail(f"DHL delivery date for {args.tracking_number}", report)
        return
    process_mailbox()


if __name__ == "__main__":
    main()
