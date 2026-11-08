"""Explicit backend-only receipt delivery. Call from an application outbox, never a visitor middleware."""
import hashlib
import hmac
import json
import re
import ssl
import time
from datetime import datetime, timezone
from urllib.error import HTTPError, URLError
from urllib.parse import urlsplit
from urllib.request import HTTPSHandler, Request, build_opener

from django.conf import settings
from .conf import public_https_url
from .rules import NoRedirects


class OutcomeDeliveryError(ValueError):
    pass


def configuration():
    value = getattr(settings, "TOURFECTO_OUTCOMES", {})
    if not isinstance(value, dict) or value.get("ENABLED") is not True:
        raise OutcomeDeliveryError("Backend outcome delivery is not enabled.")
    wid = value.get("WEBSITE_ID")
    if type(wid) is not int or wid < 1:
        raise OutcomeDeliveryError("Invalid outcome website identifier.")
    key, secret = value.get("KEY_ID", ""), value.get("SECRET", "")
    if not isinstance(key, str) or not re.fullmatch(r"[a-f0-9]{16}", key) or not isinstance(secret, str) or not re.fullmatch(r"[a-f0-9]{64}", secret):
        raise OutcomeDeliveryError("Configure the private backend signing credentials.")
    endpoint = public_https_url(value.get("ENDPOINT"))
    p = urlsplit(endpoint)
    if p.query or not p.path.endswith("/api/seo-professional/outcomes/" + str(wid)):
        raise OutcomeDeliveryError("Outcome endpoint must match the configured website.")
    return {"WEBSITE_ID": wid, "KEY_ID": key, "SECRET": secret, "ENDPOINT": endpoint}


def signed_request(event, *, now=None):
    config = configuration()
    if not isinstance(event, dict) or set(event) - {"event_id", "object_id", "type", "payment_id", "amount_minor", "currency", "page_url", "channel", "tracking_consent", "occurred_at"}:
        raise OutcomeDeliveryError("Only anonymous outcome fields are accepted.")
    if event.get("type") not in ("inquiry", "booking", "payment", "refund", "cancel"):
        raise OutcomeDeliveryError("Invalid outcome type.")
    for key in ("event_id", "object_id"):
        if not isinstance(event.get(key), str) or not re.fullmatch(r"[A-Za-z0-9_-]{8,100}", event[key]):
            raise OutcomeDeliveryError("Use opaque outcome identifiers.")
    if event["type"] in ("payment", "refund"):
        if type(event.get("amount_minor")) is not int or not 0 < event["amount_minor"] <= 1000000000000:
            raise OutcomeDeliveryError("Money must use positive integer minor units.")
        if not isinstance(event.get("payment_id"), str) or not re.fullmatch(r"[A-Za-z0-9_-]{8,100}", event["payment_id"]):
            raise OutcomeDeliveryError("Use an opaque payment identifier.")
        if not isinstance(event.get("currency"), str) or not re.fullmatch(r"[A-Z]{3}", event["currency"]):
            raise OutcomeDeliveryError("Use an uppercase three-letter currency code.")
    elif any(key in event for key in ("payment_id", "amount_minor", "currency")):
        raise OutcomeDeliveryError("Only payment and refund events carry money.")
    date = event.get("occurred_at")
    try:
        parsed = datetime.strptime(date, "%Y-%m-%dT%H:%M:%SZ").replace(tzinfo=timezone.utc)
        current = time.time() if now is None else now
        if parsed.strftime("%Y-%m-%dT%H:%M:%SZ") != date or not current - 366 * 86400 <= parsed.timestamp() <= current + 300:
            raise ValueError
    except (ValueError, TypeError):
        raise OutcomeDeliveryError("Use a real UTC outcome timestamp within the retained year.") from None
    if ("page_url" in event or "channel" in event) and event.get("tracking_consent") is not True:
        raise OutcomeDeliveryError("Page attribution requires first-party consent.")
    if "page_url" in event:
        url = public_https_url(event["page_url"])
        if urlsplit(url).query:
            raise OutcomeDeliveryError("Attribution URLs must exclude query data.")
    if "channel" in event and event["channel"] not in ("organic", "direct", "referral", "unknown"):
        raise OutcomeDeliveryError("Invalid reported acquisition channel.")
    body = json.dumps(event, ensure_ascii=False, sort_keys=True, separators=(",", ":"), allow_nan=False).encode()
    if len(body) > 20000:
        raise OutcomeDeliveryError("Outcome receipt exceeds the limit.")
    stamp = str(int(time.time() if now is None else now))
    message = "v1\n" + str(config["WEBSITE_ID"]) + "\n" + config["KEY_ID"] + "\n" + stamp + "\n" + hashlib.sha256(body).hexdigest()
    signature = hmac.new(config["SECRET"].encode(), message.encode(), hashlib.sha256).hexdigest()
    return Request(config["ENDPOINT"], data=body, method="POST", headers={
        "Content-Type": "application/json", "Accept": "application/json",
        "X-Tourfecto-Key": config["KEY_ID"], "X-Tourfecto-Time": stamp, "X-Tourfecto-Signature": signature,
    })


def send_event(event):
    """No automatic retry: retain the same immutable event in the site's durable outbox until acknowledged."""
    request = signed_request(event)
    try:
        with build_opener(NoRedirects(), HTTPSHandler(context=ssl.create_default_context())).open(request, timeout=5) as response:
            if response.status != 200:
                raise OutcomeDeliveryError("Receipt not acknowledged; retain the event for retry.")
            body = response.read(20001)
            if len(body) > 20000:
                raise OutcomeDeliveryError("Invalid outcome acknowledgement.")
        result = json.loads(body)
        if not isinstance(result, dict) or result.get("success") is not True or not isinstance(result.get("data"), dict) or result["data"].get("received") is not True:
            raise OutcomeDeliveryError("Receipt not acknowledged; retain the event for retry.")
        return {"received": True, "duplicate": result["data"].get("duplicate") is True}
    except (HTTPError, URLError, OSError, ValueError) as exc:
        if isinstance(exc, OutcomeDeliveryError):
            raise
        raise OutcomeDeliveryError("Outcome delivery unavailable; retain the event and retry its same identifier.") from None
