"""The fields of the Settings page, for tests/settings_save_test.py and tests/settings_guard_test.py."""
import html.parser


class Form(html.parser.HTMLParser):
    """The fields of #settings-form as the page draws them."""
    def __init__(self, text):
        super().__init__()
        self.fields, self.inside, self.area, self.choice = {}, False, None, None
        self.feed(text)

    def handle_starttag(self, tag, given):
        a = dict(given)
        if tag == "form":
            self.inside = a.get("id") == "settings-form"
        if not self.inside:
            return
        if tag == "option" and self.choice:
            f = self.fields[self.choice]
            if "selected" in a or f["value"] is None:
                f["value"] = a.get("value", "")
        name = a.get("name")
        if not name or tag not in ("input", "select", "textarea"):
            return
        kind = a.get("type", "text") if tag == "input" else tag
        self.fields[name] = {"type": kind, "value": a.get("value", "") if tag == "input" else "" if tag == "textarea" else None, "min": a.get("min"), "max": a.get("max"),
                             "secret": "data-secret" in a}
        self.area, self.choice = name if tag == "textarea" else None, name if tag == "select" else self.choice

    def handle_endtag(self, tag):
        if tag == "form":
            self.inside = False
        elif tag == "textarea":
            self.area = None
        elif tag == "select":
            self.choice = None

    def handle_data(self, text):
        if self.area:
            self.fields[self.area]["value"] += text
