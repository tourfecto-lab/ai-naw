"""Bounded pull/cache protocol. HTTP is used only by the management command."""
import hashlib
import json
import re
import ssl
import time
from urllib.error import HTTPError, URLError
from urllib.parse import parse_qsl, unquote, urlencode, urlsplit, urlunsplit
from urllib.request import HTTPRedirectHandler, HTTPSHandler, Request, build_opener

from django.core.cache import caches

from .conf import get_config


class RulesError(ValueError):
    """A deliberately non-secret operational error suitable for command output."""


class NoRedirects(HTTPRedirectHandler):
    def redirect_request(self, request, file, code, message, headers, new_url):
        return None


def cache_key(config):
    # A shared cache cannot leak one website's rules after credentials/settings change.
    identity = "|".join(config[key] for key in ("SITE_URL", "RULES_URL", "TOKEN"))
    return "tourfecto:rules:v1:" + hashlib.sha256(identity.encode()).hexdigest()


def same_site_url(value, config):
    if not isinstance(value, str) or len(value) > 2000 or re.search(r"[\x00-\x20\\<>\"']", value):
        return False
    try:
        p = urlsplit(value)
        return (p.scheme == "https" and p.hostname in config["HOSTS"] and p.port in (None, 443)
                and p.username is None and p.password is None and not p.fragment)
    except ValueError:
        return False


def safe_path(path):
    return (isinstance(path, str) and path.startswith("/") and not path.startswith("//")
            and len(path) <= 1000 and not re.search(r"[\x00-\x20\\?#]", path)
            and not re.search(r"%(?:2f|5c|00|2e)", path, re.I)
            and all(part not in (".", "..") for part in path.split("/")))


def normalize_path(path, *, already_decoded=False):
    """Match PHP URL paths and Django's decoded path without decoding traversal."""
    if not safe_path(path) or re.search(r"%(?![0-9a-f]{2})", path, re.I):
        raise RulesError("Invalid approved page path.")
    if already_decoded:
        # Django's request.path is decoded once by its request handler. Decoding
        # percent escapes again would let /%25D8... impersonate a different URL.
        if "%" in path:
            raise RulesError("Ambiguous encoded request path.")
        return path.rstrip("/") or "/"
    try:
        decoded = unquote(path, encoding="utf-8", errors="strict")
    except UnicodeError:
        raise RulesError("Page paths must contain valid UTF-8.") from None
    # A remaining percent sign is an ambiguous second decoding step. Do not let
    # an intermediary turn it into a different route after our approval check.
    if "%" in decoded or not safe_path(decoded):
        raise RulesError("Invalid approved page path.")
    return decoded.rstrip("/") or "/"


def line(value, limit):
    if not isinstance(value, str) or len(value) > limit or re.search(r"[\x00-\x08\x0b\x0c\x0e-\x1f]", value):
        raise RulesError("Invalid text in approved rules.")
    return " ".join(value.split())


def links(value, config, *, fixes=False):
    if not isinstance(value, list) or len(value) > (10 if fixes else 4):
        raise RulesError("Invalid approved link list.")
    result = []
    for item in value:
        if not isinstance(item, dict):
            raise RulesError("Invalid approved link.")
        if fixes:
            old, new = item.get("from"), item.get("to")
            if not same_site_url(old, config) or (new != "" and not same_site_url(new, config)):
                raise RulesError("Approved links must stay on the configured website.")
            result.append({"from": old, "to": new})
        else:
            if not same_site_url(item.get("url"), config):
                raise RulesError("Approved links must stay on the configured website.")
            title = line(item.get("title"), 150)
            if not title:
                raise RulesError("Approved links need visible text.")
            result.append({"url": item["url"], "title": title})
    return result


def jsonld(value):
    if isinstance(value, str):
        if len(value) > 20000:
            raise RulesError("Structured data exceeds the limit.")
        try:
            value = json.loads(value)
        except (ValueError, RecursionError) as exc:
            raise RulesError("Invalid structured data.") from exc
    if not isinstance(value, dict) or value.get("@context") not in (
            "https://schema.org", "http://schema.org", "https://schema.org/", "http://schema.org/"):
        raise RulesError("Structured data needs the schema.org context.")
    allowed = {
        "Article", "Organization", "LocalBusiness", "TravelAgency", "WebSite", "Person", "TouristTrip", "Product", "Offer",
        "AggregateOffer", "BreadcrumbList", "ListItem", "FAQPage", "Question", "Answer", "TouristAttraction", "TouristDestination",
        "Place", "ItemList", "AggregateRating", "ImageObject", "Trip", "Hotel", "LodgingBusiness", "Review", "Rating", "HowTo",
        "HowToStep", "PostalAddress", "GeoCoordinates", "Brand", "ContactPoint",
    }
    visited = 0

    def inspect(node, depth=0):
        nonlocal visited
        visited += 1
        if depth > 15 or visited > 1500:
            raise RulesError("Structured data exceeds the nesting budget.")
        if isinstance(node, dict):
            if "@type" in node:
                types = node["@type"] if isinstance(node["@type"], list) else [node["@type"]]
                if not types or any(not isinstance(t, str) or t not in allowed for t in types):
                    raise RulesError("Structured data contains an unsupported type.")
            for child in node.values():
                inspect(child, depth + 1)
        elif isinstance(node, list):
            for child in node:
                inspect(child, depth + 1)

    inspect(value)
    encoded = json.dumps(value, ensure_ascii=False, allow_nan=False)
    if len(encoded) > 20000:
        raise RulesError("Structured data exceeds the limit.")
    return value


def page_fields(raw, config):
    if not isinstance(raw, dict) or len(raw) > 30:
        raise RulesError("Invalid page rules.")
    result = {}
    for key, limit in (("title", 120), ("description", 500), ("viewport", 120), ("lang", 35)):
        if key in raw:
            result[key] = line(raw[key], limit)
    if "viewport" in result and result["viewport"] != "width=device-width, initial-scale=1":
        raise RulesError("Invalid viewport.")
    if "lang" in result and not re.fullmatch(r"[a-z]{2,3}(?:-[A-Za-z0-9]{2,8})?", result["lang"]):
        raise RulesError("Invalid page language.")
    if "canonical" in raw:
        if not same_site_url(raw["canonical"], config):
            raise RulesError("Canonical must stay on the configured website.")
        result["canonical"] = raw["canonical"]
    if "jsonld" in raw:
        result["jsonld"] = jsonld(raw["jsonld"])
    for key in ("related_links", "link_fix"):
        if key in raw:
            result[key] = links(raw[key], config, fixes=key == "link_fix")
    if "og" in raw:
        if not isinstance(raw["og"], dict) or len(raw["og"]) > 30:
            raise RulesError("Invalid social metadata.")
        result["og"] = {}
        for key, value in raw["og"].items():
            if not re.fullmatch(r"(?:og|twitter):[a-z_:]{2,30}", key):
                raise RulesError("Invalid social metadata key.")
            result["og"][key] = line(value, 500)
    if "hreflang" in raw:
        mapping = raw["hreflang"]
        if not isinstance(mapping, dict) or not 2 <= len(mapping) <= 6:
            raise RulesError("Invalid approved locale map.")
        result["hreflang"] = {}
        for locale, url in mapping.items():
            if not isinstance(locale, str) or not re.fullmatch(r"(?:x-default|[a-z]{2,3}(?:-[A-Za-z]{4})?(?:-[A-Za-z]{2}|-[0-9]{3})?)", locale) or not same_site_url(url, config) or urlsplit(url).query:
                raise RulesError("Locale versions must be explicit same-site HTTPS URLs.")
            if any(code.lower() == locale.lower() for code in result["hreflang"]):
                raise RulesError("Duplicate locale code.")
            if locale != "x-default" and url in (u for c, u in result["hreflang"].items() if c != "x-default"):
                raise RulesError("Language versions need distinct URLs.")
            result["hreflang"][locale] = url
        if len([c for c in mapping if c != "x-default"]) < 2:
            raise RulesError("At least two language versions are required.")
        if type(raw.get("hreflang_replace", False)) is not bool:
            raise RulesError("Locale replacement requires a boolean review flag.")
        result["hreflang_replace"] = raw.get("hreflang_replace", False)
    # robots/HSTS/redirects deliberately aren't part of this adapter's permissions.
    return result


def validate_rules(raw, config):
    if raw == []:
        raw = {}
    if not isinstance(raw, dict) or len(raw) > 100:
        raise RulesError("Invalid rules inventory.")
    result = page_fields(raw, config)
    pages = raw.get("page_rules", {})
    if pages == []:
        pages = {}
    if not isinstance(pages, dict) or len(pages) > 1000:
        raise RulesError("Invalid page inventory.")
    result["page_rules"] = {}
    for path, fields in pages.items():
        normalized = normalize_path(path)
        result["page_rules"].setdefault(normalized, {}).update(page_fields(fields, config))
    articles = raw.get("articles", {})
    if articles == []:
        articles = {}
    if not isinstance(articles, dict) or len(articles) > 100:
        raise RulesError("Invalid article inventory.")
    result["articles"] = {}
    for slug, article in articles.items():
        if not isinstance(slug, str) or not re.fullmatch(r"[a-z0-9][a-z0-9-]{0,120}", slug) or not isinstance(article, dict):
            raise RulesError("Invalid approved article.")
        url = article.get("url")
        if not same_site_url(url, config) or urlsplit(url).path != "/guides/" + slug or urlsplit(url).query:
            raise RulesError("Article URL must be its configured /guides/ URL.")
        title = line(article.get("title"), 150)
        body = article.get("body")
        if not title or not isinstance(body, str) or not body.strip() or len(body) > 12000:
            raise RulesError("Approved articles need bounded title and body.")
        date = article.get("published_at", "")
        if not isinstance(date, str) or (date and not re.fullmatch(r"\d{4}-\d{2}-\d{2}", date)):
            raise RulesError("Invalid article date.")
        clean = {"url": url, "title": title, "body": body,
                 "description": line(article.get("description", ""), 500), "published_at": date}
        clean["related_links"] = links(article.get("related_links", []), config)
        # Remote images are not fetched by this connector; no automatic image injection.
        result["articles"][slug] = clean
    withdrawn = raw.get("withdrawn_articles", [])
    if not isinstance(withdrawn, list) or len(withdrawn) > 1000 or any(
            not isinstance(s, str) or not re.fullmatch(r"[a-z0-9][a-z0-9-]{0,120}", s) for s in withdrawn):
        raise RulesError("Invalid withdrawn article inventory.")
    result["withdrawn_articles"] = withdrawn
    for slug in withdrawn:
        result["articles"].pop(slug, None)
    return result


def read_snapshot(config=None):
    config = config or get_config()
    try:
        snapshot = caches[config["CACHE_ALIAS"]].get(cache_key(config))
    except Exception:
        return None
    if not isinstance(snapshot, dict) or snapshot.get("site_url") != config["SITE_URL"]:
        return None
    stamp = snapshot.get("fetched_at")
    if type(stamp) not in (float, int) or not 0 <= time.time() - stamp <= config["MAX_STALE_SECONDS"]:
        return None
    return snapshot if isinstance(snapshot.get("rules"), dict) else None


def refresh_rules(config=None):
    config = config or get_config()
    p = urlsplit(config["RULES_URL"])
    query = [(k, v) for k, v in parse_qsl(p.query) if k not in ("token", "site", "cv")]
    query.extend([("token", config["TOKEN"]), ("site", config["SITE_URL"]), ("cv", "4")])
    endpoint = urlunsplit((p.scheme, p.netloc, p.path, urlencode(query), ""))
    opener = build_opener(NoRedirects(), HTTPSHandler(context=ssl.create_default_context()))
    request = Request(endpoint, headers={"Accept": "application/json", "Cache-Control": "no-cache", "User-Agent": "Tourfecto-Django/1.0"})
    try:
        with opener.open(request, timeout=config["HTTP_TIMEOUT_SECONDS"]) as response:
            if response.status != 200:
                raise RulesError("The platform did not return a successful rules response.")
            content_type = response.headers.get_content_type()
            if content_type != "application/json":
                raise RulesError("The platform returned a non-JSON response.")
            body = response.read(config["MAX_PAYLOAD_BYTES"] + 1)
        if len(body) > config["MAX_PAYLOAD_BYTES"]:
            raise RulesError("The platform rules response exceeds the limit.")
        payload = json.loads(body.decode("utf-8"), parse_constant=lambda _: (_ for _ in ()).throw(ValueError()))
        if not isinstance(payload, dict) or payload.get("success") is not True or not isinstance(payload.get("data"), dict) or "rules" not in payload["data"]:
            raise RulesError("The platform rules response is incomplete.")
        rules = validate_rules(payload["data"]["rules"], config)
    except (HTTPError, URLError, OSError, UnicodeError, ValueError, RecursionError) as exc:
        if isinstance(exc, RulesError):
            raise
        # Do not include a URL, read token, response body or upstream exception in logs.
        raise RulesError("Unable to refresh validated Tourfecto rules; last valid cache remains until expiry.") from None
    snapshot = {"rules": rules, "fetched_at": time.time(), "site_url": config["SITE_URL"]}
    try:
        stored = caches[config["CACHE_ALIAS"]].set(cache_key(config), snapshot, timeout=config["MAX_STALE_SECONDS"])
        if stored is False:
            raise RulesError("The shared Tourfecto cache did not accept the refresh.")
    except RulesError:
        raise
    except Exception:
        raise RulesError("The shared Tourfecto cache is unavailable; no refresh was saved.") from None
    return snapshot
