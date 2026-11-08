"""Surgical HTML edits: untouched source bytes, especially forms, stay untouched."""
import html as html_module
import json
import re
from html.parser import HTMLParser
from urllib.parse import urlsplit


def escape(value):
    return html_module.escape(str(value), quote=True)


def json_script(value):
    return (json.dumps(value, ensure_ascii=False, allow_nan=False, separators=(",", ":"))
            .replace("<", "\\u003c").replace(">", "\\u003e").replace("&", "\\u0026")
            .replace("\u2028", "\\u2028").replace("\u2029", "\\u2029"))


class Document(HTMLParser):
    def __init__(self, source):
        super().__init__(convert_charrefs=False)
        self.source = source
        self.offsets = [0]
        for match in re.finditer("\n", source):
            self.offsets.append(match.end())
        self.tokens = []
        self.open = []
        self.feed(source)

    def position(self):
        line, column = self.getpos()
        return self.offsets[line - 1] + column

    def handle_starttag(self, tag, attrs):
        start = self.position()
        protected = any(t["tag"] in ("form", "template", "textarea", "noscript") for t in self.open)
        token = {"tag": tag, "attrs": dict(attrs), "start": start,
                 "end": start + len(self.get_starttag_text()), "protected": protected}
        self.tokens.append(token)
        if tag not in ("area", "base", "br", "col", "embed", "hr", "img", "input", "link", "meta", "param", "source", "track", "wbr"):
            self.open.append(token)

    def handle_startendtag(self, tag, attrs):
        depth = len(self.open)
        self.handle_starttag(tag, attrs)
        del self.open[depth:]

    def handle_endtag(self, tag):
        start = self.position()
        end = self.source.find(">", start)
        end = end + 1 if end >= 0 else start
        for index in range(len(self.open) - 1, -1, -1):
            if self.open[index]["tag"] == tag:
                token = self.open[index]
                token["close_start"] = start
                token["close_end"] = end
                del self.open[index:]
                break


def noindex(source):
    try:
        document = Document(source)
        return any(token["tag"] == "meta" and (token["attrs"].get("name") or "").lower() in ("robots", "googlebot", "bingbot")
                   and re.search(r"\b(?:noindex|none)\b", token["attrs"].get("content") or "", re.I)
                   for token in document.tokens)
    except (ValueError, RecursionError):
        return True


def _apply(source, edits):
    # No two replacements may overlap; an insertion on a boundary is safe.
    edits.sort(key=lambda item: (item[0], item[1]))
    result = []
    cursor = 0
    for start, end, value in edits:
        if start < cursor:
            continue
        result.extend((source[cursor:start], value))
        cursor = end
    result.append(source[cursor:])
    return "".join(result)


def related_html(links):
    if not links:
        return ""
    return '<section data-tf-related><h2>Related guides and trips</h2><ul>' + "".join(
        '<li><a href="' + escape(link["url"]) + '">' + escape(link["title"]) + "</a></li>" for link in links
    ) + "</ul></section>"


def transform_html(source, page_rules, *, site_url, features="body links", guide_layout=""):
    """Input rules have already passed rules.validate_rules. Never interpret them as HTML."""
    try:
        document = Document(source)
        heads = [t for t in document.tokens if t["tag"] == "head" and "close_start" in t]
        if len(heads) != 1:
            return source
        head = heads[0]
        edits = []
        additions = ['<meta name="tourfecto-connector" content="4">',
                     '<meta name="tourfecto-connector-platform" content="django">',
                     '<meta name="tourfecto-connector-features" content="' + escape(features) + '">']
        if guide_layout in ("site", "configured"):
            additions.append('<meta name="tourfecto-guide-layout" content="' + guide_layout + '">')
        if "guides" in features.split():
            additions.extend(('<link rel="sitemap" type="application/xml" href="' + escape(site_url + "/guides/sitemap.xml") + '">',
                              '<link rel="alternate" type="text/html" title="Guides" href="' + escape(site_url + "/guides/") + '">'))
        locale_map = page_rules.get("hreflang", {})
        locale_seen = set()
        locale_conflict = False
        for token in document.tokens:
            if token["tag"] != "link" or not (head["end"] <= token["start"] < head["close_start"]) or token["protected"]:
                continue
            attrs = token["attrs"]
            if "data-tourfecto-alternate" in attrs:
                edits.append((token["start"], token["end"], ""))
                continue
            code = next((k for k in locale_map if k.lower() == (attrs.get("hreflang") or "").lower()), None)
            if code is None or "alternate" not in (attrs.get("rel") or "").lower().split():
                continue
            if page_rules.get("hreflang_replace") is True:
                edits.append((token["start"], token["end"], ""))
            elif attrs.get("href") == locale_map[code]:
                locale_seen.add(code)
            else:
                locale_conflict = True
        if not locale_conflict:
            for code, href in locale_map.items():
                if code not in locale_seen:
                    additions.append('<link rel="alternate" data-tourfecto-alternate="1" hreflang="' + escape(code) + '" href="' + escape(href) + '">')
        names = {"tourfecto-connector", "tourfecto-connector-features", "tourfecto-connector-platform", "tourfecto-guide-layout"}
        for key in ("description", "viewport"):
            if page_rules.get(key):
                names.add(key)
                additions.append('<meta name="' + key + '" content="' + escape(page_rules[key]) + '">')
        if page_rules.get("title"):
            additions.append("<title>" + escape(page_rules["title"]) + "</title>")
        if page_rules.get("canonical"):
            additions.append('<link rel="canonical" href="' + escape(page_rules["canonical"]) + '">')
        if page_rules.get("jsonld"):
            schema = page_rules["jsonld"]
            schema = json.loads(schema) if isinstance(schema, str) else schema
            additions.append('<script id="tourfecto-schema" type="application/ld+json">' + json_script(schema) + "</script>")
        social = page_rules.get("og", {})
        for key, value in social.items():
            additions.append('<meta ' + ("name" if key.startswith("twitter:") else "property") + '="' + escape(key) + '" content="' + escape(value) + '">')
        for token in document.tokens:
            attrs = token["attrs"]
            in_head = head["end"] <= token["start"] < head["close_start"] and not token["protected"]
            if in_head:
                remove = (token["tag"] == "meta" and ((attrs.get("name") or "").lower() in names
                          or attrs.get("name") in social or attrs.get("property") in social))
                remove |= token["tag"] == "title" and bool(page_rules.get("title"))
                remove |= token["tag"] == "link" and (attrs.get("rel") or "").lower() == "canonical" and bool(page_rules.get("canonical"))
                remove |= token["tag"] == "script" and attrs.get("id") == "tourfecto-schema"
                remove |= (token["tag"] == "link" and "guides" in features.split()
                           and attrs.get("href") in (site_url + "/guides/sitemap.xml", site_url + "/guides/"))
                if remove:
                    edits.append((token["start"], token.get("close_end", token["end"]), ""))
            if token["tag"] == "html" and page_rules.get("lang"):
                tag = source[token["start"]:token["end"]]
                tag = re.sub(r'''\s+lang\s*=\s*(?:"[^"]*"|'[^']*'|[^\s>]+)''', "", tag, flags=re.I)
                edits.append((token["start"], token["end"], tag[:-1] + ' lang="' + escape(page_rules["lang"]) + '">'))
            if token["tag"] == "a" and not in_head and not token["protected"]:
                target = next((item["to"] for item in page_rules.get("link_fix", []) if item["from"] == attrs.get("href")), None)
                if target is not None:
                    if target:
                        tag = source[token["start"]:token["end"]]
                        tag = re.sub(r'''(\s+href\s*=\s*)(?:"[^"]*"|'[^']*'|[^\s>]+)''', lambda m: m[1] + '"' + escape(target) + '"', tag, count=1, flags=re.I)
                        edits.append((token["start"], token["end"], tag))
                    elif "close_start" in token:
                        edits.extend(((token["start"], token["end"], ""), (token["close_start"], token["close_end"], "")))
        edits.append((head["close_start"], head["close_start"], "\n" + "\n".join(additions) + "\n"))
        if page_rules.get("related_links"):
            previous = [t for t in document.tokens if "data-tf-related" in t["attrs"] and "close_end" in t and not t["protected"]]
            for token in previous:
                edits.append((token["start"], token["close_end"], ""))
            mains = [t for t in document.tokens if t["tag"] == "main" and "close_start" in t and not t["protected"]]
            bodies = [t for t in document.tokens if t["tag"] == "body" and "close_start" in t]
            target = mains[0] if len(mains) == 1 else (bodies[0] if len(bodies) == 1 else None)
            if target:
                edits.append((target["close_start"], target["close_start"], related_html(page_rules["related_links"])))
        return _apply(source, edits)
    except (ValueError, TypeError, KeyError, RecursionError):
        return source


def _inline(text):
    parts = re.split(r"(\[[^\]\r\n]{1,500}\]\(https?://[^\s)]+\))", text)
    output = []
    for part in parts:
        match = re.fullmatch(r"\[([^\]\r\n]{1,500})\]\((https?://[^\s)]+)\)", part)
        valid = False
        if match:
            try:
                parsed = urlsplit(match[2])
                valid = bool(parsed.hostname and parsed.scheme in ("http", "https") and parsed.username is None
                             and parsed.password is None and not re.search(r"[<>\"'\\\x00-\x20]", match[2]))
            except ValueError:
                pass
        if valid:
            output.append('<a href="' + escape(match[2]) + '">' + escape(match[1]) + "</a>")
        else:
            output.append(re.sub(r"\*\*([^*\n]+)\*\*", r"<strong>\1</strong>", escape(part)))
    return "".join(output)


def article_html(body):
    """Small escaped Markdown subset compatible with the PHP guide renderer."""
    output, paragraph, items = [], [], []

    def flush():
        if paragraph:
            output.append("<p>" + "<br>".join(_inline(line) for line in paragraph) + "</p>")
            paragraph.clear()
        if items:
            output.append("<ul>" + "".join("<li>" + _inline(line) + "</li>" for line in items) + "</ul>")
            items.clear()

    for raw in body.replace("\r", "").strip().split("\n"):
        line = raw.strip()
        if not line:
            flush()
            continue
        heading = re.fullmatch(r"(#{1,3})\s+(.+?)\s*#*", line)
        bold_heading = re.fullmatch(r"\*\*([^*]{3,120})\*\*:?", line)
        if heading or bold_heading:
            flush()
            level = "3" if heading and len(heading[1]) == 3 else "2"
            text = heading[2] if heading else bold_heading[1]
            output.append("<h" + level + ">" + _inline(text) + "</h" + level + ">")
        elif re.match(r"^[-*]\s+", line):
            if paragraph:
                flush()
            items.append(re.sub(r"^[-*]\s+", "", line))
        else:
            if items:
                flush()
            paragraph.append(line)
    flush()
    return "".join(output)
