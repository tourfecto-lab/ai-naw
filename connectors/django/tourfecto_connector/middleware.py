"""Server-side HTML changes, without replacing Django requests or responses."""
import logging
import re

from django.conf import settings
from django.core.exceptions import ImproperlyConfigured

from .conf import get_config
from .html import noindex, transform_html
from .rules import RulesError, normalize_path, read_snapshot

logger = logging.getLogger(__name__)


def public_request(request, config):
    if request.method not in ("GET", "HEAD") or not request.is_secure() or request.META.get("HTTP_AUTHORIZATION"):
        return False
    try:
        if request.get_host().split(":", 1)[0].lower() not in config["HOSTS"]:
            return False
    except (ValueError, ImproperlyConfigured):
        return False
    if getattr(getattr(request, "user", None), "is_authenticated", False):
        return False
    if any(name != settings.CSRF_COOKIE_NAME for name in request.COOKIES):
        return False
    if getattr(getattr(request, "session", None), "modified", False):
        return False
    if any(key not in ("_tourfecto_audit", "tf_check") for key in request.GET):
        return False
    try:
        path = normalize_path(request.path, already_decoded=True)
    except RulesError:
        return False
    path = re.sub(r"^/[a-z]{2}(?:-[A-Za-z]{2})?(?=/)", "", path).lower() or "/"
    return not any(path == prefix.rstrip("/").lower() or path.startswith(prefix.rstrip("/").lower() + "/")
                   for prefix in config["EXCLUDED_PATHS"])


def public_response(response):
    if response.status_code != 200 or response.streaming or response.get("Content-Encoding") or response.get("Content-Disposition"):
        return False
    if response.get("Content-Type", "").split(";", 1)[0].strip().lower() != "text/html":
        return False
    if re.search(r"\b(?:private|no-store)\b", response.get("Cache-Control", ""), re.I):
        return False
    if re.search(r"\b(?:noindex|none)\b", response.get("X-Robots-Tag", ""), re.I):
        return False
    if response.get("ETag") or response.get("Last-Modified"):
        # Put ConditionalGetMiddleware outside this middleware to calculate validators afterwards.
        return False
    return not any(name != settings.CSRF_COOKIE_NAME for name in response.cookies)


class TourfectoSeoMiddleware:
    def __init__(self, get_response):
        self.get_response = get_response

    def __call__(self, request):
        response = self.get_response(request)
        try:
            config = get_config()
            if not public_request(request, config) or not public_response(response):
                return response
            if response.charset.lower() not in ("utf-8", "utf8") or len(response.content) > config["MAX_HTML_BYTES"]:
                return response
            snapshot = read_snapshot(config)
            if snapshot is None:
                return response
            source = response.content.decode("utf-8", errors="strict")
            if noindex(source):
                return response
            path = normalize_path(request.path, already_decoded=True)
            rules = snapshot["rules"]
            fields = {key: value for key, value in rules.items() if path == "/" and key in (
                "title", "description", "canonical", "viewport", "lang", "jsonld", "og")}
            fields.update(rules.get("page_rules", {}).get(path, {}))
            from .views import guides_ready
            ready = guides_ready(config)
            transformed = transform_html(source, fields, site_url=config["SITE_URL"],
                                         features="body links guides international" if ready else "body links international",
                                         guide_layout="configured" if ready else "")
            if transformed != source:
                response.content = transformed.encode("utf-8")
                if "Content-Length" in response:
                    response["Content-Length"] = str(len(response.content))
        except Exception:
            # Never leak credentials or upstream content into website error pages/logs.
            logger.warning("Tourfecto left the response unchanged: connector configuration or cache is unavailable.")
        return response
