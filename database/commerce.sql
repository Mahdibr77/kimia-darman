-- Applied once under the bootstrap advisory lock. Old orders have no reservations.
ALTER TABLE products
 ADD COLUMN cost bigint NOT NULL DEFAULT 0 CHECK (cost >= 0),
 ADD COLUMN floor_pct integer NOT NULL DEFAULT 0 CHECK (floor_pct BETWEEN 0 AND 500),
 ADD COLUMN reorder_at integer NOT NULL DEFAULT 3,
 ADD COLUMN grams integer NOT NULL DEFAULT 0,
 ADD COLUMN competitor bigint NOT NULL DEFAULT 0,
 ADD COLUMN auto_price boolean NOT NULL DEFAULT false,
 ADD COLUMN uid text NOT NULL DEFAULT '',
 ADD COLUMN seo_title text NOT NULL DEFAULT '',
 ADD COLUMN seo_description text NOT NULL DEFAULT '';
ALTER TABLE customers
 ADD COLUMN credit_limit bigint NOT NULL DEFAULT 0 CHECK (credit_limit >= 0),
 ADD COLUMN debt bigint NOT NULL DEFAULT 0 CHECK (debt >= 0),
 ADD COLUMN wallet bigint NOT NULL DEFAULT 0 CHECK (wallet >= 0),
 ADD COLUMN points bigint NOT NULL DEFAULT 0,
 ADD COLUMN cart jsonb NOT NULL DEFAULT '{}',
 ADD COLUMN cart_time timestamptz;
ALTER TABLE orders
 ADD COLUMN IF NOT EXISTS updated_at timestamptz NOT NULL DEFAULT now(),
 ADD COLUMN reserved boolean NOT NULL DEFAULT false,
 ADD COLUMN freight bigint NOT NULL DEFAULT 0,
 ADD COLUMN delivery text NOT NULL DEFAULT '',
 ADD COLUMN discount bigint NOT NULL DEFAULT 0,
 ADD COLUMN coupon text NOT NULL DEFAULT '',
 ADD COLUMN payment_method text NOT NULL DEFAULT 'manual',
 ADD COLUMN goods_cost bigint NOT NULL DEFAULT 0,
 ADD COLUMN shipping_cost bigint NOT NULL DEFAULT 0,
 ADD COLUMN reward bigint NOT NULL DEFAULT 0;
CREATE TABLE lots(
 id bigserial PRIMARY KEY, product_id bigint NOT NULL REFERENCES products,
 warehouse text NOT NULL, batch text NOT NULL, serial text, manufactured date, expires date,
 quantity int NOT NULL CHECK(quantity>=0), CHECK(expires>=manufactured), UNIQUE(product_id,serial)
);
CREATE INDEX lots_by_expiry ON lots(product_id,expires,id);
CREATE TABLE rates(
 id bigserial PRIMARY KEY, product_id bigint NOT NULL REFERENCES products, customer_id bigint REFERENCES customers,
 minimum int NOT NULL CHECK(minimum>0), price bigint NOT NULL CHECK(price>0),
 UNIQUE NULLS NOT DISTINCT (product_id,customer_id,minimum)
);
CREATE TABLE price_history(
 id bigserial PRIMARY KEY, product_id bigint NOT NULL REFERENCES products, before_price bigint, after_price bigint,
 changed_at timestamptz DEFAULT now()
);
CREATE FUNCTION record_price() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
 IF OLD.retail_price IS DISTINCT FROM NEW.retail_price THEN
 INSERT INTO price_history(product_id,before_price,after_price) VALUES(NEW.id,OLD.retail_price,NEW.retail_price);
 END IF;
 RETURN NEW;
END $$;
CREATE TRIGGER price_changes AFTER UPDATE ON products FOR EACH ROW EXECUTE FUNCTION record_price();
CREATE TABLE coupons(code text PRIMARY KEY, percent int CHECK(percent BETWEEN 1 AND 100), remaining int CHECK(remaining>=0), expires date NOT NULL);
CREATE TABLE delivery_rates(carrier text, destination text, base bigint, per_kg bigint, free_from bigint, PRIMARY KEY(carrier,destination));
CREATE TABLE ledger(id bigserial PRIMARY KEY, customer_id bigint REFERENCES customers, order_id bigint REFERENCES orders,
 kind text NOT NULL, amount bigint NOT NULL, reference text NOT NULL UNIQUE, created_at timestamptz DEFAULT now());
CREATE TABLE tickets(id bigserial PRIMARY KEY, customer_id bigint NOT NULL REFERENCES customers, kind text NOT NULL,
 message text NOT NULL, reply text DEFAULT '', created_at timestamptz DEFAULT now());
CREATE TABLE watches(customer_id bigint REFERENCES customers, product_id bigint REFERENCES products,
 price bigint, stock int, PRIMARY KEY(customer_id,product_id));
CREATE TABLE files(kind text, owner_id bigint, mime text, content text NOT NULL, PRIMARY KEY(kind,owner_id));
CREATE TABLE articles(id bigserial PRIMARY KEY,title text NOT NULL, body text NOT NULL,created_at timestamptz DEFAULT now());
CREATE TABLE devices(id bigserial PRIMARY KEY, admin_id bigint REFERENCES admin_users, customer_id bigint REFERENCES customers,
 token text NOT NULL UNIQUE, agent text NOT NULL, seen timestamptz DEFAULT now(), CHECK(num_nonnulls(admin_id,customer_id)=1));
CREATE TABLE attempts(bucket text PRIMARY KEY, hits int, started timestamptz);
CREATE TABLE notices(id bigserial PRIMARY KEY, customer_id bigint REFERENCES customers, message text, created_at timestamptz DEFAULT now());
CREATE TABLE jobs(id bigserial PRIMARY KEY, kind text NOT NULL, state text DEFAULT 'queued', detail text DEFAULT '',
 created_at timestamptz DEFAULT now(), finished_at timestamptz);
CREATE UNIQUE INDEX one_job ON jobs(kind) WHERE state IN ('queued','running');
CREATE TABLE imports(provider text,remote_id text,items jsonb NOT NULL,created_at timestamptz DEFAULT now(), PRIMARY KEY(provider,remote_id));
CREATE TABLE dispatch(id bigserial PRIMARY KEY,kind text,order_id bigint REFERENCES orders, state text DEFAULT 'new',created_at timestamptz DEFAULT now());
CREATE UNIQUE INDEX one_shipment ON dispatch(order_id) WHERE kind IN ('post','tipax') AND state IN ('new','sent');
CREATE TABLE drafts(id bigserial PRIMARY KEY,product_id bigint REFERENCES products,body text,title text DEFAULT '',description text DEFAULT '',created_at timestamptz DEFAULT now());
CREATE VIEW catalog AS SELECT p.*, p.stock - COALESCE((SELECT sum(quantity) FROM lots WHERE product_id=p.id AND expires<CURRENT_DATE),0) AS available,
 EXISTS(SELECT FROM files WHERE kind='image' AND owner_id=p.id) AS picture FROM products p;
INSERT INTO site_settings(setting_key,setting_value) VALUES ('commerce_schema','1');
