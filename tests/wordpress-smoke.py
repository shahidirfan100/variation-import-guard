"""Exercise real WordPress admin form submissions and CSV downloads on loopback."""

import csv
import io
import os
from http.cookiejar import CookieJar
from html.parser import HTMLParser
from pathlib import Path
from urllib.parse import urlencode, urlsplit
from urllib.request import HTTPCookieProcessor, ProxyHandler, Request, build_opener
from uuid import uuid4


class DashboardMarkup(HTMLParser):
    def __init__(self, document):
        super().__init__()
        self.inputs = {}
        self.selected = {}
        self.downloads = {}
        self.select = None
        self.feed(document)

    def handle_starttag(self, tag, attributes):
        attrs = dict(attributes)
        if tag == "input" and attrs.get("type") == "hidden":
            self.inputs[attrs["name"]] = attrs.get("value", "")
        if tag == "select":
            self.select = attrs.get("name")
        if tag == "option" and self.select and "selected" in attrs:
            self.selected[self.select] = attrs["value"]
        if tag == "a" and "admin-post.php" in attrs.get("href", ""):
            url = attrs["href"]
            for kind in ("fixed", "report"):
                if f"kind={kind}" in url:
                    self.downloads[kind] = url

    def handle_endtag(self, tag):
        if tag == "select":
            self.select = None


origin = os.environ["VIG_TEST_ORIGIN"]
assert urlsplit(origin).hostname == "127.0.0.1", "Run against the disposable loopback WordPress site."
opener = build_opener(ProxyHandler({}), HTTPCookieProcessor(CookieJar()))
page_url = "/wp-admin/tools.php?page=variation-import-guard"
nonce_name = "variation_import_guard_nonce"
admin_post = "/wp-admin/admin-post.php"


def request(path, fields=None, content_type=None):
    if path.startswith("/"):
        path = origin + path
    assert path.startswith(origin + "/"), "Unexpected request outside the test WordPress site."
    data = fields
    if isinstance(fields, dict):
        data = urlencode(fields).encode()
    headers = {"Content-Type": content_type} if content_type else {}
    with opener.open(Request(path, data=data, headers=headers), timeout=20) as response:
        return response.read(), response.headers


def render(path, fields=None, content_type=None):
    return request(path, fields, content_type)[0].decode()


def csv_rows(payload):
    return list(csv.DictReader(io.StringIO(payload.decode("utf-8"))))


def preflight(csv_data, catalog_check=False):
    upload_page = render(page_url)
    assert "Choose a CSV file" in upload_page, "Missing the upload page."
    upload = DashboardMarkup(upload_page)
    boundary = uuid4().hex
    fields = [
        ("action", "variation_import_guard_stage"),
        (nonce_name, upload.inputs[nonce_name]),
    ]
    body = "".join(
        f'--{boundary}\r\nContent-Disposition: form-data; name="{name}"\r\n\r\n{value}\r\n'
        for name, value in fields
    )
    body += (
        f'--{boundary}\r\nContent-Disposition: form-data; name="variation_import_guard_file"; '
        f'filename="catalog.csv"\r\nContent-Type: text/csv\r\n\r\n{csv_data}\r\n--{boundary}--\r\n'
    )
    mapping_html = render(admin_post, body.encode(), f"multipart/form-data; boundary={boundary}")
    assert "Confirm the columns" in mapping_html, "The CSV upload did not reach column mapping."
    mapping = DashboardMarkup(mapping_html)
    for index, field in enumerate(("type", "sku", "parent")):
        assert mapping.selected[f"mapping[{field}]"] == str(index), f"Wrong default mapping for {field}."
    staged = {
        "action": "variation_import_guard_process",
        "token": mapping.inputs["token"],
        nonce_name: mapping.inputs[nonce_name],
        **mapping.selected,
    }
    if catalog_check:
        staged["catalog_check"] = "1"
    result_html = render(admin_post, staged)
    assert "Preflight results" in result_html, "The mapped file did not reach the result screen."
    result = DashboardMarkup(result_html)
    downloads = {}
    for kind, expected in (("fixed", "corrected"), ("report", "report")):
        payload, headers = request(result.downloads[kind])
        assert headers.get_content_type() == "text/csv", f"{kind} response is not a CSV download."
        assert headers.get_filename() == f"variation-import-{expected}.csv"
        downloads[kind] = payload
    return result_html, downloads


render("/wp-login.php")
render(
    "/wp-login.php",
    {"log": "demo-admin", "pwd": os.environ["VIG_TEST_PASSWORD"], "testcookie": "1", "redirect_to": origin + page_url},
)

catalog_csv = io.StringIO()
catalog = csv.writer(catalog_csv, lineterminator="\n")
catalog.writerows(
    [
        ["Type", "SKU", "Parent", "Regular price", "Stock", "Attribute 1 name", "Attribute 1 value(s)", "Name"],
        ["simple", "VIG-STORE-PRODUCT", "", "99.00", "", "", "", "Existing catalog item"],
        ["variation", "VIG-ORPHAN", "VIG-MISSING", "12.00", "2", "Color", "Blue", "Unmatched variation"],
    ]
)
result, downloads = preflight(catalog_csv.getvalue(), catalog_check=True)
assert "Store SKU matching ran as a read-only check." in result, "The live catalog check did not run."
report = {row["Check"] for row in csv_rows(downloads["report"])}
assert {"catalog_sku_exists", "missing_parent"} <= report, f"Missing expected catalog findings: {report}"

ready_csv = """product_type,item_code,parent_sku,price,qty,color,Name
child,VIG-NEW-TEE-BLUE,VIG-NEW-TEE,19.95,4,Blue,Smoke test tee blue
parent,VIG-NEW-TEE,,,,"Blue, Red",Smoke test tee
"""
result, downloads = preflight(ready_csv)
report = {row["Check"] for row in csv_rows(downloads["report"])}
assert report == {"parent_after_variation"}, f"Unexpected preflight findings: {report}"
rows = csv_rows(downloads["fixed"])
assert [row["SKU"] for row in rows] == ["VIG-NEW-TEE", "VIG-NEW-TEE-BLUE"]
assert rows[1]["Attribute 1 value(s)"] == "Blue"
Path(os.environ["VIG_CORRECTED_CSV"]).write_bytes(downloads["fixed"])
print("PASS: real WordPress admin upload, mapping, populated WooCommerce catalog check, row repair, and CSV downloads")
