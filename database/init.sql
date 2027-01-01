CREATE TABLE IF NOT EXISTS products (
 id BIGSERIAL PRIMARY KEY,
 sku VARCHAR(80) UNIQUE,
 name VARCHAR(240) NOT NULL,
 description TEXT NOT NULL DEFAULT '',
 category VARCHAR(160) NOT NULL DEFAULT '',
 unit VARCHAR(80) NOT NULL DEFAULT 'عدد',
 stock INTEGER NOT NULL DEFAULT 0 CHECK (stock >= 0),
 retail_price BIGINT NOT NULL DEFAULT 0 CHECK (retail_price >= 0),
 wholesale_price BIGINT NOT NULL DEFAULT 0 CHECK (wholesale_price >= 0),
 active BOOLEAN NOT NULL DEFAULT TRUE,
 created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
CREATE TABLE IF NOT EXISTS orders (
 id BIGSERIAL PRIMARY KEY,
 customer_name VARCHAR(180) NOT NULL,
 phone VARCHAR(40) NOT NULL,
 customer_type VARCHAR(20) NOT NULL CHECK (customer_type IN ('retail','wholesale')),
 shipping_method VARCHAR(30) NOT NULL CHECK (shipping_method IN ('post','tipax','city_courier')),
 address TEXT NOT NULL,
 items JSONB NOT NULL,
 total BIGINT NOT NULL CHECK (total >= 0),
 status VARCHAR(30) NOT NULL DEFAULT 'pending',
 created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
