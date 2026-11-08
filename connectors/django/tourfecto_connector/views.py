"""Explicitly mounted, approved virtual guides; native Wagtail pages are unchanged."""
import re
from urllib.parse import urlsplit
from xml.sax.saxutils import escape as xml_escape

from django.http import Http404, HttpResponse, HttpResponseNotAllowed
from django.core.exceptions import ImproperlyConfigured
from django.template import TemplateDoesNotExist, TemplateSyntaxError
from django.template.loader import get_template, render_to_string
from django.urls import NoReverseMatch, Resolver404, resolve, reverse
from django.utils.safestring import mark_safe

from .conf import get_config
from .html import Document, article_html, related_html, transform_html
from .rules import read_snapshot


def guides_ready(config):
    if not config["GUIDES_ENABLED"] or not config["ARTICLE_TEMPLATE"] or not config["INDEX_TEMPLATE"]:
        return False
    try:
        if (reverse("tourfecto_connector:article", kwargs={"slug": "tourfecto-connection-check"}) != "/guides/tourfecto-connection-check"
                or reverse("tourfecto_connector:index") != "/guides/"
                or reverse("tourfecto_connector:sitemap") != "/guides/sitemap.xml"):
            return False
        expected = (("/guides/", index), ("/guides/sitemap.xml", sitemap),
                    ("/guides/tourfecto-connection-check", article))
        if any(resolve(path).func is not handler for path, handler in expected):
            return False
        for key in ("ARTICLE_TEMPLATE", "INDEX_TEMPLATE"):
            template = get_template(config[key])
            source = getattr(getattr(template, "template", None), "source", "")
            if not re.search(r"{%\s*extends\s+", source):
                return False
    except (NoReverseMatch, Resolver404, TemplateDoesNotExist, TemplateSyntaxError):
        return False
    return True


def _inventory(request):
    if request.method not in ("GET", "HEAD"):
        return None
    try:
        config = get_config()
    except ImproperlyConfigured:
        raise Http404 from None
    # Approved guides are public documents, including for logged-in visitors or analytics cookies.
    if (not guides_ready(config) or not request.is_secure()
            or urlsplit("https://" + request.get_host()).hostname not in config["HOSTS"]):
        raise Http404
    snapshot = read_snapshot(config)
    if snapshot is None:
        return config, None
    return config, snapshot["rules"]


def _unavailable():
    # An outage is not evidence that an approved publication was withdrawn.
    return HttpResponse("Guide temporarily unavailable.", status=503,
                        headers={"X-Robots-Tag": "noindex", "Cache-Control": "no-store", "Retry-After": "60"})


def _response(source, request, *, content_type="text/html; charset=utf-8"):
    response = HttpResponse(source, content_type=content_type)
    response["Cache-Control"] = "no-store"
    if request.method == "HEAD":
        response["Content-Length"] = str(len(response.content))
        response.content = b""
    return response


def _configured_document(source):
    document = Document(source)
    return (len([t for t in document.tokens if t["tag"] == "head" and "close_start" in t]) == 1
            and len([t for t in document.tokens if t["tag"] == "body" and "close_start" in t]) == 1
            and any("data-tourfecto-guide" in t["attrs"] for t in document.tokens))


def article(request, slug):
    if request.method not in ("GET", "HEAD"):
        return HttpResponseNotAllowed(["GET", "HEAD"])
    config, rules = _inventory(request)
    if rules is None:
        return _unavailable()
    item = rules.get("articles", {}).get(slug)
    if not item or slug in rules.get("withdrawn_articles", []):
        raise Http404
    body = article_html(item["body"])
    context = {"tourfecto_article": {**item, "body_html": mark_safe(body),
                                    "related_html": mark_safe(related_html(item.get("related_links", [])))},
               "tourfecto_site_url": config["SITE_URL"]}
    try:
        source = render_to_string(config["ARTICLE_TEMPLATE"], context, request=request)
    except (TemplateDoesNotExist, TemplateSyntaxError):
        return HttpResponse("Guide layout unavailable.", status=503, headers={"X-Robots-Tag": "noindex", "Cache-Control": "no-store"})
    if not _configured_document(source) or body not in source:
        return HttpResponse("Guide layout unavailable.", status=503, headers={"X-Robots-Tag": "noindex", "Cache-Control": "no-store"})
    schema = {"@type": "Article", "headline": item["title"], "mainEntityOfPage": item["url"], "url": item["url"]}
    if item.get("published_at"):
        schema["datePublished"] = item["published_at"]
    fields = {"title": item["title"], "description": item["description"], "canonical": item["url"],
              "related_links": item.get("related_links", [])}
    fields.update(rules.get("page_rules", {}).get("/guides/" + slug, {}))
    approved = fields.pop("jsonld", None)
    nodes = [schema]
    if approved:
        for node in approved.get("@graph", [approved]):
            if isinstance(node, dict) and node.get("@type") != "Article":
                nodes.append(node)
    fields["jsonld"] = {"@context": "https://schema.org", "@graph": nodes}
    source = transform_html(source, fields, site_url=config["SITE_URL"], features="body links guides", guide_layout="configured")
    return _response(source, request)


def index(request):
    if request.method not in ("GET", "HEAD"):
        return HttpResponseNotAllowed(["GET", "HEAD"])
    config, rules = _inventory(request)
    if rules is None:
        return _unavailable()
    items = list(rules.get("articles", {}).values())
    try:
        source = render_to_string(config["INDEX_TEMPLATE"], {"tourfecto_articles": items, "tourfecto_site_url": config["SITE_URL"]}, request=request)
    except (TemplateDoesNotExist, TemplateSyntaxError):
        return HttpResponse("Guide layout unavailable.", status=503, headers={"X-Robots-Tag": "noindex", "Cache-Control": "no-store"})
    if not _configured_document(source):
        return HttpResponse("Guide layout unavailable.", status=503, headers={"X-Robots-Tag": "noindex", "Cache-Control": "no-store"})
    fields = {"canonical": config["SITE_URL"] + "/guides/"}
    fields.update(rules.get("page_rules", {}).get("/guides", {}))
    source = transform_html(source, fields, site_url=config["SITE_URL"], features="body links guides", guide_layout="configured")
    return _response(source, request)


def sitemap(request):
    if request.method not in ("GET", "HEAD"):
        return HttpResponseNotAllowed(["GET", "HEAD"])
    config, rules = _inventory(request)
    if rules is None:
        return _unavailable()
    entries = ["<url><loc>" + xml_escape(item["url"]) + "</loc></url>" for item in rules.get("articles", {}).values()]
    source = '<?xml version="1.0" encoding="utf-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' + "".join(entries) + "</urlset>"
    return _response(source, request, content_type="application/xml; charset=utf-8")
