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


def check_layout(admin_session, product_id, quote_id):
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
            expect(page.locator(".products .caption")).to_have_text("تماس بگیرید")
            photo = page.locator(".products .photo img")
            photo.scroll_into_view_if_needed()
            expect(photo).to_have_js_property("naturalWidth", 1)
            assert photo.bounding_box()["width"] > 90
            expect(page.locator(".products .price:not(.caption)")).to_contain_text("1,000")
            activate(".tile-tools summary")
            measure(page, width)
            activate(".tile-tools summary")
            # Stress the grid without changing the shared catalog.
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
            assert columns == (2 if width < 820 else 3 if width < 1100 else 4), (width, columns)
            activate("#theme")
            expect(page.locator("html")).to_have_attribute("data-theme", "dark")
            activate(f'.tile a.photo[href="/product?id={quote_id}"]')
            expect(page).to_have_url(BASE + "/product?id=" + quote_id)
            expect(page.locator('.product-detail form[action="/cart"]')).to_have_count(0)
            expect(page.locator(".product-detail .caption")).to_have_text("تماس بگیرید")
            measure(page, width)
            visit("/")
            activate(f'.tile h2 a[href="/product?id={product_id}"]')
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
                if path == "/management":
                    editor = page.locator('form[action="/admin/product"]')
                    editor.locator("[name=price_mode]").select_option("text")
                    expect(editor.locator("[name=retail]")).to_be_hidden()
                    editor.locator("[name=price_text]").fill("قیمت روز")
                    measure(page, width)
                    editor.locator("[name=price_mode]").select_option("price")
                    expect(editor.locator("[name=retail]")).to_be_visible()
                    expect(editor.locator("[name=price_text]")).to_be_disabled()
                    saved = page.locator('form[action="/admin/product-update"]').filter(
                        has=page.locator(f'input[name=id][value="{quote_id}"]'))
                    expect(saved.locator("[name=price_mode]")).to_have_value("text")
                    expect(saved.locator("[name=price_text]")).to_have_value("تماس بگیرید")
                page.locator("details").evaluate_all("items => items.forEach(el => el.open = true)")
                measure(page, width)
            context.close()
            print(f"RTL layout {width}x{height}, {columns} columns, store/cart/account/admin passed", flush=True)
        browser.close()
