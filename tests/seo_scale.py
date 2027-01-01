"""Exercise sitemap partitioning and pagination on the disposable CI catalog."""
import os
from http.client import HTTPConnection
import subprocess
import unittest
import xml.etree.ElementTree as ET


class LargeCatalog(unittest.TestCase):
    def page(self, path):
        http = HTTPConnection("127.0.0.1", 18080, timeout=15)
        try:
            http.request("GET", path)
            res = http.getresponse()
            self.assertEqual(200, res.status, path)
            return res.read().decode()
        finally:
            http.close()

    def test_segments(self):
        self.assertEqual(os.environ.get("GITHUB_ACTIONS"), "true")
        sql = """
        INSERT INTO products (name, category_id, retail_price, stock)
        SELECT 'آزمایشی ' || i, (SELECT id FROM categories WHERE slug='care'), 100, 1
        FROM generate_series(1,5000) AS i;
        INSERT INTO articles (title,body) SELECT 'خبر '||i,'شرح' FROM generate_series(1,12) AS i;
        """
        subprocess.run(["docker", "compose", "exec", "-T", "db", "sh", "-ec",
                        'psql -Xq -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" "$POSTGRES_DB"'],
                       input=sql, text=True, check=True)
        root = ET.fromstring(self.page("/sitemap.xml"))
        origin = "https://shop.example.com"
        parts = [node.text for node in root.findall("{*}sitemap/{*}loc")]
        self.assertEqual(parts, [origin + "/sitemap-1.xml", origin + "/sitemap-2.xml"])
        links = []
        for url in parts:
            index = ET.fromstring(self.page(url.removeprefix(origin)))
            entries = [node.text for node in index.findall("{*}url/{*}loc")]
            self.assertLessEqual(len(entries), 5000)
            links.extend(entries)
        self.assertEqual(len(links), len(set(links)))
        self.assertEqual(sum("/product?id=" in url for url in links), 5001)
        self.assertEqual(sum("/articles?id=" in url for url in links), 13)
        for path in ["/", "/category/care", "/articles"]:
            second = path + "?page=2"
            self.assertIn('rel="next" href="' + second + '"', self.page(path))
            html = self.page(second + "&utm_source=test")
            self.assertIn('rel="canonical" href="' + origin + second + '"', html)
            self.assertIn('rel="prev" href="' + path + '"', html)
        print("Large catalog, segmented sitemap and pagination checks passed")


if __name__ == "__main__":
    unittest.main(verbosity=2)
