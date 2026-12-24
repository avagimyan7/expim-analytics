-- Справочники
CREATE TABLE products (
    id          INTEGER PRIMARY KEY,
    sku         TEXT NOT NULL UNIQUE,          -- внутренний артикул
    name        TEXT NOT NULL
);

CREATE TABLE marketplaces (
    code        TEXT PRIMARY KEY,              -- 'ozon', 'wb'
    name        TEXT NOT NULL
);

-- Один товар на разных площадках живёт под разными ID (offer_id / nmID)
CREATE TABLE marketplace_products (
    id              INTEGER PRIMARY KEY,
    product_id      INTEGER NOT NULL REFERENCES products(id),
    marketplace     TEXT    NOT NULL REFERENCES marketplaces(code),
    external_id     TEXT    NOT NULL,
    UNIQUE (marketplace, external_id)
);

-- Поступления: каждая партия = свой слой FIFO со своей ценой
CREATE TABLE receipts (
    id          INTEGER PRIMARY KEY,
    received_at TEXT    NOT NULL,              -- ISO-дата
    product_id  INTEGER NOT NULL REFERENCES products(id),
    qty         INTEGER NOT NULL CHECK (qty > 0),
    unit_cost   INTEGER NOT NULL CHECK (unit_cost >= 0)   -- копейки
);

-- Продажи. external_id + marketplace = ключ идемпотентности при загрузке из API
CREATE TABLE sales (
    id          INTEGER PRIMARY KEY,
    sold_at     TEXT    NOT NULL,
    marketplace TEXT    NOT NULL REFERENCES marketplaces(code),
    product_id  INTEGER NOT NULL REFERENCES products(id),
    qty         INTEGER NOT NULL CHECK (qty > 0),
    unit_price  INTEGER NOT NULL CHECK (unit_price >= 0), -- копейки
    external_id TEXT,
    UNIQUE (marketplace, external_id)
);

-- Возвраты (в прототипе хранятся, в расчёт пока не входят, см. README)
CREATE TABLE sale_returns (
    id          INTEGER PRIMARY KEY,
    sale_id     INTEGER NOT NULL REFERENCES sales(id),
    returned_at TEXT    NOT NULL,
    qty         INTEGER NOT NULL CHECK (qty > 0)
);

-- Расходы площадки. sale_id заполнен, если расход относится к конкретной продаже
CREATE TABLE expenses (
    id          INTEGER PRIMARY KEY,
    incurred_at TEXT    NOT NULL,
    marketplace TEXT    NOT NULL REFERENCES marketplaces(code),
    product_id  INTEGER REFERENCES products(id),
    sale_id     INTEGER REFERENCES sales(id),
    type        TEXT    NOT NULL CHECK (type IN ('commission','logistics','ads','other')),
    amount      INTEGER NOT NULL                -- копейки
);

-- Результат FIFO: какая партия закрыла какую продажу. Пересчитывается целиком
-- при любом изменении поступлений/продаж, поэтому правки «задним числом» безопасны.
CREATE TABLE fifo_allocations (
    id          INTEGER PRIMARY KEY,
    sale_id     INTEGER NOT NULL REFERENCES sales(id) ON DELETE CASCADE,
    receipt_id  INTEGER NOT NULL REFERENCES receipts(id) ON DELETE CASCADE,
    qty         INTEGER NOT NULL,
    unit_cost   INTEGER NOT NULL
);

CREATE INDEX idx_sales_date       ON sales(sold_at);
CREATE INDEX idx_receipts_product ON receipts(product_id, received_at);
CREATE INDEX idx_expenses_sale    ON expenses(sale_id);
CREATE INDEX idx_alloc_sale       ON fifo_allocations(sale_id);
