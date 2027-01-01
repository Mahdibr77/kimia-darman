-- Fresh-install schema for Kimia Darman. Keep all DDL idempotent.
CREATE TABLE IF NOT EXISTS customers (
 id BIGSERIAL PRIMARY KEY,
 full_name VARCHAR(180) NOT NULL,
 phone VARCHAR(40) NOT NULL UNIQUE,
 email VARCHAR(254),
 customer_type VARCHAR(20) NOT NULL DEFAULT 'retail' CHECK (customer_type IN ('retail','wholesale')),
 wholesale_status VARCHAR(20) NOT NULL DEFAULT 'not_requested' CHECK (wholesale_status IN ('not_requested','pending','approved','rejected')),
 business_name VARCHAR(220),
 business_registration_no VARCHAR(100),
 is_active BOOLEAN NOT NULL DEFAULT TRUE,
 created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
 updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE TABLE IF NOT EXISTS categories (
 id BIGSERIAL PRIMARY KEY,
 parent_id BIGINT REFERENCES categories(id) ON DELETE SET NULL,
 name VARCHAR(180) NOT NULL,
 slug VARCHAR(200) NOT NULL UNIQUE,
 description TEXT NOT NULL DEFAULT '',
 sort_order INTEGER NOT NULL DEFAULT 0,
 active BOOLEAN NOT NULL DEFAULT TRUE
);

CREATE TABLE IF NOT EXISTS products (
 id BIGSERIAL PRIMARY KEY,
 category_id BIGINT REFERENCES categories(id) ON DELETE SET NULL,
 sku VARCHAR(80) UNIQUE,
 name VARCHAR(240) NOT NULL,
 slug VARCHAR(260) UNIQUE,
 description TEXT NOT NULL DEFAULT '',
 category VARCHAR(160) NOT NULL DEFAULT '',
 unit VARCHAR(80) NOT NULL DEFAULT 'عدد',
 stock INTEGER NOT NULL DEFAULT 0 CHECK (stock >= 0),
 retail_price BIGINT NOT NULL DEFAULT 0 CHECK (retail_price >= 0),
 wholesale_price BIGINT NOT NULL DEFAULT 0 CHECK (wholesale_price >= 0),
 min_wholesale_qty INTEGER NOT NULL DEFAULT 1 CHECK (min_wholesale_qty > 0),
 active BOOLEAN NOT NULL DEFAULT TRUE,
 created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
 updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE TABLE IF NOT EXISTS product_variants (
 id BIGSERIAL PRIMARY KEY,
 product_id BIGINT NOT NULL REFERENCES products(id) ON DELETE CASCADE,
 sku VARCHAR(80) UNIQUE,
 title VARCHAR(180) NOT NULL,
 attributes JSONB NOT NULL DEFAULT '{}'::jsonb,
 unit VARCHAR(80) NOT NULL DEFAULT 'عدد',
 stock INTEGER NOT NULL DEFAULT 0 CHECK (stock >= 0),
 retail_price BIGINT NOT NULL DEFAULT 0 CHECK (retail_price >= 0),
 wholesale_price BIGINT NOT NULL DEFAULT 0 CHECK (wholesale_price >= 0),
 active BOOLEAN NOT NULL DEFAULT TRUE
);

CREATE TABLE IF NOT EXISTS stock_movements (
 id BIGSERIAL PRIMARY KEY,
 product_id BIGINT NOT NULL REFERENCES products(id),
 variant_id BIGINT REFERENCES product_variants(id),
 quantity_delta INTEGER NOT NULL CHECK (quantity_delta <> 0),
 reason VARCHAR(40) NOT NULL CHECK (reason IN ('opening','purchase','sale','return','correction')),
 reference VARCHAR(120),
 note TEXT NOT NULL DEFAULT '',
 created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE TABLE IF NOT EXISTS orders (
 id BIGSERIAL PRIMARY KEY,
 customer_id BIGINT REFERENCES customers(id) ON DELETE SET NULL,
 customer_name VARCHAR(180) NOT NULL,
 phone VARCHAR(40) NOT NULL,
 customer_type VARCHAR(20) NOT NULL CHECK (customer_type IN ('retail','wholesale')),
 shipping_method VARCHAR(30) NOT NULL CHECK (shipping_method IN ('post','tipax','city_courier')),
 address TEXT NOT NULL,
 items JSONB NOT NULL,
 total BIGINT NOT NULL CHECK (total >= 0),
 status VARCHAR(30) NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','confirmed','processing','shipped','completed','cancelled')),
 payment_status VARCHAR(20) NOT NULL DEFAULT 'unpaid' CHECK (payment_status IN ('unpaid','pending','paid','failed','refunded')),
 created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE TABLE IF NOT EXISTS payment_transactions (
 id BIGSERIAL PRIMARY KEY,
 order_id BIGINT NOT NULL REFERENCES orders(id) ON DELETE CASCADE,
 provider VARCHAR(80) NOT NULL,
 provider_reference VARCHAR(180),
 amount BIGINT NOT NULL CHECK (amount > 0),
 status VARCHAR(20) NOT NULL DEFAULT 'created' CHECK (status IN ('created','pending','paid','failed','refunded')),
 safe_metadata JSONB NOT NULL DEFAULT '{}'::jsonb,
 created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE TABLE IF NOT EXISTS shipping_events (
 id BIGSERIAL PRIMARY KEY,
 order_id BIGINT NOT NULL REFERENCES orders(id) ON DELETE CASCADE,
 carrier VARCHAR(30) NOT NULL CHECK (carrier IN ('post','tipax','city_courier')),
 tracking_code VARCHAR(160),
 status VARCHAR(40) NOT NULL DEFAULT 'pending',
 event_note TEXT NOT NULL DEFAULT '',
 created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE TABLE IF NOT EXISTS integration_settings (
 id BIGSERIAL PRIMARY KEY,
 provider VARCHAR(40) NOT NULL UNIQUE CHECK (provider IN ('digikala','torob','basalam','post','tipax','payment')),
 enabled BOOLEAN NOT NULL DEFAULT FALSE,
 public_config JSONB NOT NULL DEFAULT '{}'::jsonb,
 credential_reference VARCHAR(200),
 updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE INDEX IF NOT EXISTS idx_products_active_category ON products(active, category_id);
CREATE INDEX IF NOT EXISTS idx_products_name ON products(name);
CREATE INDEX IF NOT EXISTS idx_orders_created_status ON orders(created_at DESC, status);
CREATE INDEX IF NOT EXISTS idx_orders_phone ON orders(phone);
CREATE INDEX IF NOT EXISTS idx_stock_movements_product ON stock_movements(product_id, created_at DESC);
