"""End-to-end checks against the disposable Compose stack in CI."""
from concurrent.futures import ThreadPoolExecutor
import base64
import io
import json
import xml.etree.ElementTree as ET
import zipfile
import os
import re
import secrets
import unittest
from http.client import HTTPConnection
from http.cookies import SimpleCookie
from urllib.parse import urlencode


class StoreTest(unittest.TestCase):
    def setUp(self):
        self.cookies = SimpleCookie()

    def request(self, path, fields=None, *, status=200, redirect=None):
        conn = HTTPConnection("127.0.0.1", 18080, timeout=10)
        headers = {"Cookie": "; ".join(f"{k}={v.coded_value}" for k, v in self.cookies.items())}
        body = None
        if fields is not None:
            body = urlencode(fields)
            headers["Content-Type"] = "application/x-www-form-urlencoded"
        try:
            conn.request("GET" if fields is None else "POST", path, body, headers)
            response = conn.getresponse()
            self.headers = response.headers
            html = response.read().decode()
            for key, value in response.getheaders():
                if key.lower() == "set-cookie":
                    self.cookies.load(value)
            self.assertEqual(response.status, 302 if redirect else status, path)
            self.assertEqual(response.getheader("Location"), redirect, path)
            return html
        finally:
            conn.close()

    def upload(self, path, name, data, csrf, expected, fields=None):
        boundary = secrets.token_hex(12)
        parts = {"csrf": csrf, **(fields or {})}
        values = "".join(f'--{boundary}\r\nContent-Disposition: form-data; name="{k}"\r\n\r\n{v}\r\n'
                         for k, v in parts.items())
        body = (values + f'--{boundary}\r\nContent-Disposition: form-data; name="file"; filename="{name}"\r\n'
                'Content-Type: application/octet-stream\r\n\r\n').encode() + data + f'\r\n--{boundary}--\r\n'.encode()
        conn = HTTPConnection("127.0.0.1", 18080, timeout=10)
        try:
            conn.request("POST", path, body, {"Content-Type": "multipart/form-data; boundary=" + boundary,
                                              "Cookie": "PHPSESSID=" + self.cookies["PHPSESSID"].value})
            response = conn.getresponse()
            response.read()
            self.assertEqual(response.status, expected, name)
        finally:
            conn.close()

    def form(self, path):
        match = re.search(r'name="csrf" value="([0-9a-f]{64})"', self.request(path))
        self.assertIsNotNone(match, path)
        return {"csrf": match[1]}

    def test_management_and_store(self):
        setup, login = "/management/setup", "/management/login"
        self.request("/admin", redirect="/management")
        self.request("/management", redirect=setup)
        credentials = {"username": "test-manager", "password": secrets.token_hex(24)}
        fields = self.form(setup) | credentials | {"setup_token": os.environ["ADMIN_SETUP_TOKEN"]}
        self.request(setup, fields | {"setup_token": ""}, status=403)
        self.request(setup, fields | {"password": "س" * 8}, status=422)
        self.request(setup, fields | {"password": "س" * 37}, status=422)
        self.assertIn("مدیر اصلی ساخته شد", self.request(setup, fields))
        self.assertIn("پنل مدیریت", self.request("/management"))
        self.request("/management/logout", redirect=login)
        self.request("/management", redirect=login)
        self.request(setup, redirect=login)
        form = self.form(login)
        self.request(setup, fields | form, status=403)
        self.assertIn("درخواست نامعتبر", self.request(login, credentials, status=403))
        self.assertIn("درخواست نامعتبر", self.request(login, credentials | {"csrf[]": "invalid"}, status=403))
        self.request(login, form | credentials | {"password": ""}, status=401)
        self.request(login, form | credentials, redirect="/management")
        print("Initial setup, one-time lock, logout and login passed")

        form = self.form("/management")
        links = {"instagram": "https://example.org/profile", "telegram": "invalid"}
        self.request("/admin/social-settings", form | links, status=422)
        self.assertNotIn(links["instagram"], self.request("/"))
        self.request("/admin/social-settings", form | {"instagram": links["instagram"]}, redirect="/admin")
        self.assertIn(links["instagram"], self.request("/"))
        print("Invalid social links leave settings unchanged")

        product = {"name": "محصول آزمایشی", "stock": 3, "retail": 1000, "wholesale": 800,
                   "unit": "عدد", "description": "", "category": "", "sku": "test-item"}
        self.request("/admin/product", form | product, redirect="/admin")
        home = self.request("/")
        self.assertIn(product["name"], home)
        product_id = re.search(r'name="id" value="([0-9]+)"', home)[1]
        toggle = form | {"id": product_id}
        self.request("/admin/product-toggle", toggle | {"active": "0"}, redirect="/admin")
        self.assertNotIn(product["name"], self.request("/"))
        self.request("/admin/product-toggle", toggle | {"active": "1"}, redirect="/admin")
        self.assertIn(product["name"], self.request("/"))
        print("Product creation, deactivation and reactivation passed")
        self.price_display_checks(toggle, product)
        custom = form | {"name": "کالای استعلامی", "stock": 3, "sku": "quote-only",
                         "price_mode": "text", "price_text": "تماس بگیرید"}
        # A one-pixel PNG exercises the same file decoder and WebP conversion as real uploads.
        png = base64.b64decode("iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=")
        self.upload("/admin/product", "fixture.png", png, form["csrf"], 302, custom)
        quote_id = re.search(r'name="id" value="([0-9]+)"', self.request("/?q=quote-only"))[1]
        self.assertNotEqual(quote_id, product_id)
        self.assertIn("تماس بگیرید", self.request("/?q=quote-only"))
        self.assertIn('src="/image?id=' + quote_id + '"', self.request("/?q=quote-only"))
        self.upload("/admin/product-update", "invalid.png", b"bad", form["csrf"], 422,
                    custom | {"id": quote_id, "price_text": "نباید ذخیره شود"})
        self.assertIn("تماس بگیرید", self.request("/?q=quote-only"))
        if os.environ.get("KIMIA_BROWSER_TEST") == "1":
            from responsive import check_layout
            check_layout(self.cookies["PHPSESSID"].value, product_id, quote_id)
        self.request("/admin/product-toggle", form | {"id": quote_id, "active": "0"}, redirect="/admin")

        self.request("/admin/logout", redirect=login)
        self.request("/admin/product-toggle", self.form("/") | {"id": product_id, "active": "0"}, status=403)
        self.request("/cart", self.form("/") | {"id": product_id}, redirect="/cart")
        order = self.form("/cart") | {"name": "مشتری آزمایشی", "phone": "00000000000",
                                      "type": "retail", "shipping": "post", "address": "نشانی آزمایشی"}
        self.assertIn("درخواست ثبت شد", self.request("/checkout", order))
        self.assertNotIn(product["name"], self.request("/cart"))
        self.request(login, self.form(login) | credentials, redirect="/management")
        self.assertIn(order["name"], self.request("/management"))
        print("Customer order and dashboard visibility passed")


        self.business_checks(product_id)

    def price_display_checks(self, toggle, product):
        guest = StoreTest()
        guest.setUp()
        item = guest.form("/") | {"id": toggle["id"]}
        guest.request("/cart", item, redirect="/cart")
        guest.request("/compare", item, redirect="/compare")
        update = toggle | product | {"price_mode": "text"}
        for text in ("   ", "س" * 61, "\u200c"):
            self.request("/admin/product-update", update | {"price_text": text}, status=422)
        self.request("/admin/product-update", update | {"price_text": "تماس <تست>", "retail": 0}, redirect="/admin")
        for path in ("/", "/?q=test-item", "/product?id=" + item["id"], "/compare", "/cart"):
            body = guest.request(path)
            self.assertIn("تماس &lt;تست&gt;", body)
            for forbidden in ("1,000", '"offers"', "افزودن به سبد", "تماس <تست>", 'action="/checkout"'):
                self.assertNotIn(forbidden, body)
        guest.request("/cart", item, status=409)
        guest.request("/checkout", item | {"name": "test", "phone": "123", "address": "A", "shipping": "post"}, status=409)
        guest.request("/cart", item | {"set": 1, "qty": 0}, redirect="/cart")
        self.assertIn("سبد شما خالی است", guest.request("/cart"))
        self.assertIn('name="retail" value="1000"', self.request("/management"))
        self.request("/admin/product-update", product | toggle | {"price_mode": "price", "retail": 0}, status=422)
        self.request("/admin/product-update", product | toggle | {"price_mode": "price"}, redirect="/admin")
        self.assertIn("1,000", guest.request("/"))
        print("Custom caption, escaping, stale carts, checkout guard and restored price passed")

    def business_checks(self, pid):
        for section in ("reports", "inventory", "pricing", "sales", "finance", "support",
                        "content", "operations", "security", "services", "export", "log"):
            self.request("/manage/" + section)
        self.assertIn("<svg", self.request("/manage/barcode?id=" + pid))
        self.assertIn("schema.org", self.request("/product?id=" + pid))
        self.assertIn("/product?id=", self.request("/sitemap.xml"))
        self.assertIn("محصول آزمایشی", self.request("/?q=test-item"))
        admin = self.form("/management")
        buyer = StoreTest()
        buyer.setUp()
        details = {"name": "مشتری عمده", "phone": "09100000001", "password": secrets.token_hex(22)}
        buyer.request("/account/register", buyer.form("/account") | details, redirect="/account")
        profile = buyer.form("/account")
        buyer.request("/account/wholesale", profile | {"business": "test", "registration": "123"}, redirect="/account")
        buyer.request("/manage/finance", status=403)
        buyer.request("/invoice?id=1", status=404)
        lot = {"id": pid, "op": "lot", "warehouse": "A", "batch": "expired", "quantity": 3, "expires": "2000-01-01"}
        self.request("/manage/inventory", admin | lot, redirect="/manage/inventory")
        buyer.request("/cart", profile | {"id": pid, "qty": 3}, status=409)
        self.request("/manage/inventory", admin | lot | {"batch": "fresh", "expires": "2099-01-01"}, redirect="/manage/inventory")
        buyer.request("/cart", profile | {"id": pid, "qty": 3}, redirect="/cart")
        self.assertIn("3,000", buyer.request("/cart"))
        self.request("/admin/customer-wholesale", admin | {"id": 1, "decision": "approved"}, redirect="/admin")
        self.request("/manage/pricing", admin | {"op": "rate", "customer": 1, "minimum": 3, "price": 700, "id": pid}, redirect="/manage/pricing")
        self.request("/admin/product-update", admin | {"id": pid, "name": "محصول آزمایشی", "sku": "test-item",
                     "price_mode": "text", "price_text": "استعلام"}, redirect="/admin")
        detail = buyer.request("/product?id=" + pid)
        self.assertNotIn("قیمت عمده برحسب تعداد", detail)
        self.assertIn('action="/account/ticket"', detail)
        buyer.upload("/account/import", "order.csv", b"sku,qty\ntest-item,2\n", profile["csrf"], 422)
        self.request("/admin/product-update", admin | {"id": pid, "name": "محصول آزمایشی", "sku": "test-item",
                     "price_mode": "price", "retail": 1000, "wholesale": 800}, redirect="/admin")
        buyer.upload("/account/import", "order.csv", b"sku,qty\ntest-item,2\n", profile["csrf"], 302)
        self.assertIn("1,600", buyer.request("/cart"))
        book = io.BytesIO()
        with zipfile.ZipFile(book, "w") as z:
            z.writestr("xl/worksheets/sheet1.xml",
                       '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
                       '<sheetData><row><c r="A1" t="inlineStr"><is><t>test-item</t></is></c>'
                       '<c r="B1"><v>3</v></c></row></sheetData></worksheet>')
        buyer.upload("/account/import", "order.xlsx", book.getvalue(), profile["csrf"], 302)
        buyer.upload("/account/import", "bad.csv", b"sku,qty\nmissing,1\n", profile["csrf"], 422)
        self.assertIn("2,100", buyer.request("/cart"))
        self.request("/manage/sales", admin | {"op": "rate", "city": "*", "carrier": "post", "base": 100, "free": 0, "kg": 0}, redirect="/manage/sales")
        self.request("/manage/finance", admin | {"id": 1, "op": "limit", "amount": 2200}, redirect="/manage/finance")
        fields = profile | {"name": details["name"], "phone": details["phone"], "address": "test", "shipping": "post", "payment": "credit"}
        self.assertIn("2,200", buyer.request("/checkout", fields | {"preview": 1}))
        buyer.request("/checkout", fields | {"confirm_total": 2100}, status=409)
        self.assertIn("درخواست ثبت شد", buyer.request("/checkout", fields | {"confirm_total": 2200}))
        self.assertIn("2,200", buyer.request("/invoice?id=2"))
        self.assertIn("موجودی 2 ", buyer.request("/"))
        self.assertIn("بدهی 2,200", buyer.request("/account"))
        self.request("/admin/order-status", admin | {"id": 2, "status": "cancelled"}, redirect="/admin")
        self.request("/admin/order-status", admin | {"id": 2, "status": "cancelled"}, status=409)
        self.assertIn("بدهی 0", buyer.request("/account"))
        self.assertIn("موجودی 5 ", buyer.request("/"))
        self.assertIn("fresh", self.request("/manage/inventory"))
        self.request("/manage/finance", admin | {"op": "paid", "id": 1, "amount": 1000, "reference": "one"}, redirect="/manage/finance")
        self.request("/manage/finance", admin | {"op": "paid", "id": 1, "amount": 1000, "reference": "one"}, status=409)
        self.assertIn("receipt:one", self.request("/manage/export"))
        self.request("/manage/reports")
        print("Wholesale rates, credit, inventory, cancellation and duplicate receipt checks passed")
        role = {"username": "stock-only", "password": secrets.token_hex(22)}
        self.request("/manage/security", admin | role | {"op": "create", "role": "warehouse"}, redirect="/manage/security")
        staff = StoreTest()
        staff.setUp()
        staff.request("/management/login", staff.form("/management/login") | role, redirect="/management")
        staff.request("/manage/finance", status=403)
        staff.request("/manage/inventory")
        self.request("/manage/security", admin | {"op": "revoke", "id": 2}, redirect="/manage/security")
        staff.request("/manage/inventory", redirect="/management")
        print("Staff permissions and device revocation passed")

        self.request("/manage/finance", admin | {"op": "deposit", "id": 1, "amount": 1000, "reference": "two"}, redirect="/manage/finance")
        self.request("/manage/finance", admin | {"op": "coupon", "code": "sale", "percent": 10, "remaining": 1,
                                               "expires": "2099-12-12"}, redirect="/manage/finance")
        buyer.request("/cart", profile | {"id": pid}, redirect="/cart")
        wallet = fields | {"payment": "wallet", "coupon": "sale", "confirm_total": 820}
        buyer.request("/checkout", wallet)
        self.assertIn("کیف پول 180", buyer.request("/account"))
        self.request("/admin/order-status", admin | {"id": 3, "status": "cancelled"}, redirect="/admin")
        self.assertIn("کیف پول 1,000", buyer.request("/account"))
        print("CSV, XLSX, coupon, wallet and reversal passed")

        clients = [StoreTest(), StoreTest()]
        for client in clients:
            client.setUp()
            client.request("/cart", client.form("/") | {"id": pid, "qty": 5}, redirect="/cart")

        def race(client):
            conn = HTTPConnection("127.0.0.1", 18080, timeout=10)
            try:
                body = urlencode(client.form("/cart") | {"name": "guest", "phone": "00000000000",
                                                        "shipping": "post", "address": "test"})
                headers = {"Content-Type": "application/x-www-form-urlencoded",
                           "Cookie": "PHPSESSID=" + client.cookies["PHPSESSID"].value}
                conn.request("POST", "/checkout", body, headers)
                response = conn.getresponse()
                response.read()
                return response.status
            finally:
                conn.close()

        with ThreadPoolExecutor(max_workers=2) as pool:
            self.assertEqual(sorted(pool.map(race, clients)), [200, 409])
        self.assertIn("موجودی 0 ", self.request("/"))
        print("Concurrent checkout for the last five units passed")

        self.request("/manage/services", admin | {"op": "draft", "id": pid}, redirect="/manage/services")
        self.request("/manage/services", admin | {"op": "analysis"}, redirect="/manage/services")
        self.assertEqual(2, self.request("/manage/services").count("Fixture suggestion"))
        self.request("/manage/finance", admin | {"op": "expense", "reference": "ad", "amount": 50}, redirect="/manage/finance")
        self.assertIn("950 ریال", self.request("/manage/reports"))
        self.assertNotIn("Fixture suggestion", self.request("/"))
        self.request("/manage/services", admin | {"op": "sync", "provider": "torob", "minutes": 0}, redirect="/manage/services")
        self.request("/admin/order-status", admin | {"id": 1, "status": "confirmed"}, redirect="/admin")
        self.request("/manage/sales", admin | {"id": 1, "op": "ship"}, redirect="/manage/sales")
        self.request("/admin/stock-adjust", admin | {"product_id": pid, "delta": 1, "reason": "purchase"}, redirect="/admin")
        buyer.request("/cart", profile | {"id": pid}, redirect="/cart")
        result = buyer.request("/checkout", fields | {"payment": "manual"})
        oid = re.search(r"سفارش شماره ([0-9]+)", result)[1]
        gateway = profile | {"id": oid, "provider": "payment_a"}
        buyer.request("/gateway", gateway | {"action": "start"}, redirect="https://stub/checkout")
        self.request("/admin/order-status", admin | {"id": oid, "status": "cancelled"}, status=409)
        returning = StoreTest()
        returning.setUp()
        self.assertIn("/invoice?id=" + oid, returning.request("/payment-return?id=" + oid))
        self.assertFalse(returning.cookies)
        buyer.request("/gateway", gateway | {"action": "verify"}, redirect="/invoice?id=" + oid)
        buyer.request("/gateway", gateway | {"action": "verify"}, status=409)
        self.assertIn("payment_a:local-receipt", self.request("/manage/export"))
        print("Isolated adapter checkout, duplicate verification and draft review passed")

        self.seo_checks(admin, pid)

    def seo_checks(self, admin, pid):
        origin = "https://shop.example.com"
        visitor = StoreTest()
        visitor.setUp()
        visitor.request("/manage/seo", status=403)
        dashboard = self.request("/manage/seo")
        self.assertIn("وضعیت اینماد", dashboard)
        self.assertNotIn("نماد تأییدشده", visitor.request("/"))
        self.request("/manage/seo", admin | {"op": "home", "title": "فروش تجهیزات",
                     "description": "معرفی فروشگاه", "verify": "test_code"}, redirect="/manage/seo")
        self.request("/admin/category", admin | {"name": "مراقبت", "slug": "care", "parent_id": ""}, redirect="/admin")
        self.request("/manage/seo", admin | {"op": "category", "id": 1, "title": "گروه مراقبت",
                     "description": "شرح دسته"}, redirect="/manage/seo")
        self.request("/manage/seo", admin | {"op": "product", "id": pid, "title": "عنوان سفارشی",
                     "description": "اطلاعات محصول", "body": "شرح کالا", "category_id": 1}, redirect="/manage/seo")
        self.request("/manage/content", admin | {"op": "article", "title": "خبر فروشگاه",
                     "body": "متن آزمایشی"}, redirect="/manage/content")
        self.request("/manage/seo", admin | {"op": "article", "id": 1,
                     "title": "عنوان مجله", "description": "خلاصه مجله"}, redirect="/manage/seo")

        def metadata(path, canonical):
            html = visitor.request(path)
            self.assertEqual([origin + canonical], re.findall(r'<link rel="canonical" href="([^"]+)"', html))
            self.assertIn('property="og:url" content="' + origin + canonical + '"', html)
            self.assertIn('name="twitter:card"', html)
            self.assertNotIn("noindex", html)
            schemas = [json.loads(raw) for raw in re.findall(r'<script type="application/ld\+json">(.*?)</script>', html)]
            return html, {x["@type"]: x for x in schemas}

        home, data = metadata("/?utm_source=campaign", "/")
        self.assertIn('name="google-site-verification" content="test_code"', home)
        self.assertIn("WebSite", data)
        self.assertIn("Organization", data)
        self.assertIn('href="/category/care"', home)
        product = "/product?id=" + pid
        html, data = metadata(product + "&ref=campaign", product)
        self.assertIn("<title>عنوان سفارشی | کیمیا درمان</title>", html)
        self.assertEqual(data["Product"]["offers"]["price"], 1000)
        self.assertEqual(data["Product"]["offers"]["availability"], "https://schema.org/OutOfStock")
        self.assertEqual(data["BreadcrumbList"]["itemListElement"][1]["item"], origin + "/category/care")
        category, data = metadata("/category/care", "/category/care")
        self.assertIn("گروه مراقبت", category)
        self.assertEqual(data["ItemList"]["itemListElement"][0]["url"], origin + product)
        article, data = metadata("/articles?id=1", "/articles?id=1")
        self.assertIn("عنوان مجله", article)
        self.assertEqual(data["Article"]["description"], "خلاصه مجله")
        for path in ("/cart", "/account", "/compare", "/management/login", "/?q=test-item"):
            self.assertIn("noindex", visitor.request(path))
            self.assertIn("noindex", visitor.headers["X-Robots-Tag"])
        for path in ("/?page=2", "/articles?id=abc", "/product?id[]=1", "/category/missing", "/sitemap-20.xml"):
            self.assertIn("noindex", visitor.request(path, status=404))
        self.assertIn("Sitemap: " + origin + "/sitemap.xml", visitor.request("/robots.txt"))
        def urls():
            root = ET.fromstring(visitor.request("/sitemap.xml"))
            return {el.text for el in root.findall("{*}url/{*}loc")}
        self.assertEqual(urls(), {origin + x for x in ("/", "/articles", "/articles?id=1", "/category/care", product)})
        self.request("/admin/product-toggle", admin | {"id": pid, "active": "0"}, redirect="/admin")
        self.assertNotIn(origin + product, urls())
        self.assertNotIn(origin + "/category/care", urls())
        visitor.request(product, status=404)
        self.request("/admin/product-toggle", admin | {"id": pid, "active": "1"}, redirect="/admin")
        print("SEO metadata, public pages, sitemap, canonical URLs, privacy and dashboard checks passed")


if __name__ == "__main__":
    unittest.main(verbosity=2)
