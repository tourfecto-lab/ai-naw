from tests import bootstrap  # Configure Django before importing connector modules.
import json
import unittest
from html.parser import HTMLParser

from tourfecto_connector.html import transform_html
from tests.urls import HTML


class Elements(HTMLParser):
    def __init__(self, html):
        super().__init__()
        self.tags = []
        self.feed(html)

    def handle_starttag(self, tag, attrs):
        self.tags.append((tag, dict(attrs)))


class HtmlTransformationTests(unittest.TestCase):
    def test_head_changes_preserve_native_schema_scripts_and_form_bytes(self):
        changed = transform_html(HTML, {"title": "Approved diving holiday title", "description": "Approved factual diving holiday description."}, site_url="https://example.test")
        self.assertIn("<title>Approved diving holiday title</title>", changed)
        self.assertNotIn("Original page title", changed)
        self.assertEqual(sum(tag == "title" for tag, attrs in Elements(changed).tags), 1)
        self.assertIn('"name":"Native business"', changed)
        self.assertIn('window.example = "</head><main>literal in script</main>";', changed)
        form = HTML[HTML.index("<form"):HTML.index("</form>") + 7]
        self.assertIn(form, changed)
        self.assertIn('<meta name="tourfecto-connector" content="4">', changed)

    def test_untrusted_plain_values_are_escaped(self):
        title = 'Approved title <img src=x onerror=alert(1)> & "quoted"'
        changed = transform_html(HTML, {"title": title, "description": 'A description " onmouseover="bad" <script>bad()</script>'}, site_url="https://example.test")
        self.assertNotIn("<img src=x", changed)
        self.assertNotIn("<script>bad()", changed)
        self.assertIn("&lt;img", changed)
        parsed = Elements(changed)
        metas = [attrs for tag, attrs in parsed.tags if tag == "meta" and attrs.get("name") == "description"]
        self.assertEqual(len(metas), 1)
        self.assertNotIn("onmouseover", metas[0])

    def test_connector_jsonld_never_closes_its_script(self):
        schema = {"@context": "https://schema.org", "@type": "Organization", "name": "</script><script>alert(1)</script>"}
        changed = transform_html(HTML, {"jsonld": json.dumps(schema)}, site_url="https://example.test")
        self.assertNotIn("</script><script>alert(1)</script>", changed)
        self.assertIn('"name":"Native business"', changed)
        self.assertEqual(sum(tag == "script" and attrs.get("id") == "tourfecto-schema" for tag, attrs in Elements(changed).tags), 1)

    def test_reapplying_the_same_metadata_does_not_duplicate_owned_tags(self):
        fields = {"title": "Approved holiday title", "description": "Approved description for a real diving holiday."}
        first = transform_html(HTML, fields, site_url="https://example.test")
        twice = transform_html(first, fields, site_url="https://example.test")
        parsed = Elements(twice)
        self.assertEqual(sum(tag == "meta" and attrs.get("name") == "tourfecto-connector" for tag, attrs in parsed.tags), 1)
        self.assertEqual(sum(tag == "meta" and attrs.get("name") == "description" for tag, attrs in parsed.tags), 1)
        self.assertEqual(sum(tag == "title" for tag, attrs in parsed.tags), 1)

    def test_related_links_and_link_repairs_leave_form_action_intact(self):
        changed = transform_html(HTML, {
            "link_fix": [{"from": "https://example.test/broken", "to": "https://example.test/diving"}],
            "related_links": [{"url": "https://example.test/diving", "title": "Diving & wrecks"}],
        }, site_url="https://example.test")
        self.assertIn('action="/submit/"', changed)
        self.assertIn('href="https://example.test/diving"', changed)
        self.assertIn("Diving &amp; wrecks", changed)
        self.assertNotIn('href="https://example.test/broken"', changed)
        self.assertIn('value="UNCHANGED_CSRF"', changed)

    def test_missing_head_document_is_left_untouched(self):
        fragment = '<main><form method="post"><input name="csrfmiddlewaretoken" value="original"></form></main>'
        self.assertEqual(transform_html(fragment, {"title": "Approved holiday title"}, site_url="https://example.test"), fragment)
