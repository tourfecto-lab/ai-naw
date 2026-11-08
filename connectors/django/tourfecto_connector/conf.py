"""Deployment-only settings, never values from a visitor's query or Host header."""
import ipaddress
import re
from urllib.parse import urlsplit

from django.conf import settings
from django.core.exceptions import ImproperlyConfigured


DEFAULT_EXCLUDED_PATHS = (
    "/admin", "/accounts", "/account", "/login", "/logout", "/register",
    "/checkout", "/cart", "/booking", "/bookings", "/payment", "/payments",
    "/api", "/search", "/preview", "/documents", "/password", "/reset-password",
)


def public_https_url(value, *, origin=False):
    if not isinstance(value, str) or len(value) > 2000 or re.search(r"[\x00-\x20\\]", value):
        raise ImproperlyConfigured("Tourfecto URLs must be fixed HTTPS URLs.")
    parsed = urlsplit(value)
    try:
        valid_port = parsed.port in (None, 443)
    except ValueError:
        valid_port = False
    host = (parsed.hostname or "").lower()
    if (parsed.scheme != "https" or not valid_port or parsed.username is not None
            or parsed.password is not None or parsed.fragment or not host
            or host == "localhost" or host.endswith((".localhost", ".local", ".internal"))):
        raise ImproperlyConfigured("Tourfecto URLs must use a public HTTPS host, without credentials or fragments.")
    try:
        address = ipaddress.ip_address(host)
    except ValueError:
        if "." not in host or not re.fullmatch(r"[a-z0-9.-]+", host):
            raise ImproperlyConfigured("Tourfecto URLs must use a public HTTPS host.")
    else:
        if not address.is_global:
            raise ImproperlyConfigured("Private network destinations are not allowed.")
    if origin and (parsed.path not in ("", "/") or parsed.query):
        raise ImproperlyConfigured("SITE_URL must be an origin, without a path or query.")
    return value.rstrip("/") if origin else value


def get_config():
    supplied = getattr(settings, "TOURFECTO_SEO", {})
    if not isinstance(supplied, dict):
        raise ImproperlyConfigured("TOURFECTO_SEO must be a dictionary.")
    result = {
        "CACHE_ALIAS": "default", "MAX_STALE_SECONDS": 900,
        "HTTP_TIMEOUT_SECONDS": 5, "MAX_PAYLOAD_BYTES": 2000000,
        "MAX_HTML_BYTES": 2000000, "GUIDES_ENABLED": False,
        "ARTICLE_TEMPLATE": "", "INDEX_TEMPLATE": "",
        "ALLOWED_HOST_ALIASES": [], "EXCLUDED_PATHS": DEFAULT_EXCLUDED_PATHS,
    }
    result.update(supplied)
    result["SITE_URL"] = public_https_url(result.get("SITE_URL"), origin=True)
    result["RULES_URL"] = public_https_url(result.get("RULES_URL"))
    if not isinstance(result.get("TOKEN"), str) or not re.fullmatch(r"[0-9]{1,12}\.[a-f0-9]{32}", result["TOKEN"]):
        raise ImproperlyConfigured("Set the site-specific Tourfecto read token on the server.")
    for key, minimum, maximum in (("MAX_STALE_SECONDS", 60, 3600), ("HTTP_TIMEOUT_SECONDS", 1, 15),
                                 ("MAX_PAYLOAD_BYTES", 1024, 2000000), ("MAX_HTML_BYTES", 1024, 5000000)):
        if type(result[key]) is not int or not minimum <= result[key] <= maximum:
            raise ImproperlyConfigured(f"Invalid Tourfecto {key} limit.")
    host = urlsplit(result["SITE_URL"]).hostname
    aliases = result["ALLOWED_HOST_ALIASES"]
    if not isinstance(aliases, (list, tuple)) or len(aliases) > 8:
        raise ImproperlyConfigured("ALLOWED_HOST_ALIASES must be a short list of explicit hosts.")
    for alias in aliases:
        if not isinstance(alias, str) or not re.fullmatch(r"[a-z0-9.-]+", alias):
            raise ImproperlyConfigured("Invalid Tourfecto host alias.")
    result["HOSTS"] = frozenset([host, *aliases])
    if not isinstance(result["EXCLUDED_PATHS"], (tuple, list)) or any(
            not isinstance(p, str) or not p.startswith("/") for p in result["EXCLUDED_PATHS"]):
        raise ImproperlyConfigured("EXCLUDED_PATHS must contain absolute paths.")
    if type(result["GUIDES_ENABLED"]) is not bool:
        raise ImproperlyConfigured("GUIDES_ENABLED must be true or false.")
    for key in ("ARTICLE_TEMPLATE", "INDEX_TEMPLATE", "CACHE_ALIAS"):
        if not isinstance(result[key], str) or len(result[key]) > 250:
            raise ImproperlyConfigured(f"Invalid Tourfecto {key}.")
    return result
