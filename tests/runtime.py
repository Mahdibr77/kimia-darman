"""End-to-end checks against the disposable Compose stack in CI."""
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
            html = response.read().decode()
            for key, value in response.getheaders():
                if key.lower() == "set-cookie":
                    self.cookies.load(value)
            self.assertEqual(response.status, 302 if redirect else status, path)
            self.assertEqual(response.getheader("Location"), redirect, path)
            return html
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


if __name__ == "__main__":
    unittest.main(verbosity=2)
