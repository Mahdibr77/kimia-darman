"""Exercise the rendered RTL shop and management pages on the disposable CI stack."""
from playwright.sync_api import sync_playwright, expect

BASE = "http://127.0.0.1:18080"
SIZES = [(320, 568), (360, 800), (390, 844), (430, 932), (768, 1024),
         (1024, 768), (1366, 768), (1440, 900)]


def measure(page, width):
    expect(page.locator("main h1")).to_be_visible()
    result = page.evaluate("""() => {
        const root = document.documentElement;
        const outside = [...document.querySelectorAll(
            'header,nav,a,button,.card,input,textarea,select,summary,footer,img'
        )].filter(el => {
            const rect = el.getBoundingClientRect();
            return rect.width && (rect.left < -1 || rect.right > root.clientWidth + 1);
        }).map(el => el.tagName + '.' + el.className);
        return [root.clientWidth, root.scrollWidth, getComputedStyle(root).direction, outside];
    }""")
    assert result == [width, width, "rtl", []], (page.url, width, result)


def check_layout(admin_session, product_id):
    with sync_playwright() as pw:
        browser = pw.chromium.launch(channel="chrome")
        for width, height in SIZES:
            touch = width <= 768
            context = browser.new_context(viewport={"width": width, "height": height},
                                          is_mobile=touch, has_touch=touch, base_url=BASE)
            page = context.new_page()
            page.set_default_timeout(5000)

            def visit(path):
                response = page.goto(path)
                assert response.status == 200 and page.url == BASE + path, path
                measure(page, width)

            def activate(selector):
                button = page.locator(selector).first
                button.tap() if touch else button.click()

            visit("/")
            # Stress the grid without changing the shared single-product fixture.
            page.locator(".grid .tile").first.evaluate("""tile => {
                for (let i = 0; i < 4; i++) {
                    const copy = tile.cloneNode(true);
                    copy.querySelector('h2 a').textContent += ' ' + 'SKU'.repeat(34);
                    tile.parentNode.append(copy);
                }
            }""")
            measure(page, width)
            columns = page.locator(".grid").evaluate(
                "el => getComputedStyle(el).gridTemplateColumns.split(' ').length")
            assert columns == min(4, (width - (24 if width <= 600 else 40) + 14) // 269), (width, columns)
            activate("#theme")
            expect(page.locator("html")).to_have_attribute("data-theme", "dark")
            activate(".tile h2 a")
            expect(page).to_have_url(BASE + "/product?id=" + product_id)
            expect(page.locator("html")).to_have_attribute("data-theme", "dark")
            measure(page, width)
            activate('.tile form[action="/cart"] button')
            expect(page).to_have_url(BASE + "/cart")
            expect(page.locator('form[action="/checkout"] button')).to_be_visible()
            measure(page, width)
            activate('header a[href="/account"]')
            expect(page).to_have_url(BASE + "/account")
            measure(page, width)
            visit("/management/login")
            context.add_cookies([{"name": "PHPSESSID", "value": admin_session, "url": BASE + "/"}])
            for path in ("/management", "/manage/seo", "/manage/reports", "/manage/inventory"):
                visit(path)
                expect(page.locator("nav.panel")).to_be_visible()
                page.locator("details").evaluate_all("items => items.forEach(el => el.open = true)")
                measure(page, width)
            context.close()
            print(f"RTL layout {width}x{height}, {columns} columns, store/cart/account/admin passed", flush=True)
        browser.close()
