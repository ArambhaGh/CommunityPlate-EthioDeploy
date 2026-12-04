-- 002: structured donation data; safe to resume after an interrupted MySQL migration.
CREATE TABLE IF NOT EXISTS food_categories (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(60) NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    UNIQUE KEY uq_food_categories_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO food_categories (id, name) VALUES
    (1, 'Cooked meals'),
    (2, 'Bakery and bread'),
    (3, 'Fruits and vegetables'),
    (4, 'Packaged food'),
    (5, 'Dairy'),
    (6, 'Beverages'),
    (7, 'Other');

-- Add food_category_id only if it is missing.
SET @ddl = IF((
    SELECT COUNT(*) FROM information_schema.columns
    WHERE table_schema = DATABASE()
      AND table_name = 'donations'
      AND column_name = 'food_category_id'
) = 0, 'ALTER TABLE donations ADD COLUMN food_category_id INT UNSIGNED NULL', 'SELECT 1');
PREPARE migration_stmt FROM @ddl;
EXECUTE migration_stmt;
DEALLOCATE PREPARE migration_stmt;

-- Add quantity_value only if it is missing.
SET @ddl = IF((
    SELECT COUNT(*) FROM information_schema.columns
    WHERE table_schema = DATABASE()
      AND table_name = 'donations'
      AND column_name = 'quantity_value'
) = 0, 'ALTER TABLE donations ADD COLUMN quantity_value DECIMAL(10, 2) NULL', 'SELECT 1');
PREPARE migration_stmt FROM @ddl;
EXECUTE migration_stmt;
DEALLOCATE PREPARE migration_stmt;

-- Add quantity_unit only if it is missing.
SET @ddl = IF((
    SELECT COUNT(*) FROM information_schema.columns
    WHERE table_schema = DATABASE()
      AND table_name = 'donations'
      AND column_name = 'quantity_unit'
) = 0, 'ALTER TABLE donations ADD COLUMN quantity_unit VARCHAR(20) NULL', 'SELECT 1');
PREPARE migration_stmt FROM @ddl;
EXECUTE migration_stmt;
DEALLOCATE PREPARE migration_stmt;

-- Add diet_type only if it is missing.
SET @ddl = IF((
    SELECT COUNT(*) FROM information_schema.columns
    WHERE table_schema = DATABASE()
      AND table_name = 'donations'
      AND column_name = 'diet_type'
) = 0, 'ALTER TABLE donations ADD COLUMN diet_type VARCHAR(20) NULL', 'SELECT 1');
PREPARE migration_stmt FROM @ddl;
EXECUTE migration_stmt;
DEALLOCATE PREPARE migration_stmt;

-- Add prepared_at only if it is missing.
SET @ddl = IF((
    SELECT COUNT(*) FROM information_schema.columns
    WHERE table_schema = DATABASE()
      AND table_name = 'donations'
      AND column_name = 'prepared_at'
) = 0, 'ALTER TABLE donations ADD COLUMN prepared_at DATETIME NULL', 'SELECT 1');
PREPARE migration_stmt FROM @ddl;
EXECUTE migration_stmt;
DEALLOCATE PREPARE migration_stmt;

-- Add expires_at only if it is missing.
SET @ddl = IF((
    SELECT COUNT(*) FROM information_schema.columns
    WHERE table_schema = DATABASE()
      AND table_name = 'donations'
      AND column_name = 'expires_at'
) = 0, 'ALTER TABLE donations ADD COLUMN expires_at DATETIME NULL', 'SELECT 1');
PREPARE migration_stmt FROM @ddl;
EXECUTE migration_stmt;
DEALLOCATE PREPARE migration_stmt;

-- Add storage_condition only if it is missing.
SET @ddl = IF((
    SELECT COUNT(*) FROM information_schema.columns
    WHERE table_schema = DATABASE()
      AND table_name = 'donations'
      AND column_name = 'storage_condition'
) = 0, 'ALTER TABLE donations ADD COLUMN storage_condition VARCHAR(20) NULL', 'SELECT 1');
PREPARE migration_stmt FROM @ddl;
EXECUTE migration_stmt;
DEALLOCATE PREPARE migration_stmt;

-- Add fk_donations_category only if it is missing.
SET @ddl = IF((
    SELECT COUNT(*) FROM information_schema.table_constraints
    WHERE constraint_schema = DATABASE()
      AND table_name = 'donations'
      AND constraint_name = 'fk_donations_category'
      AND constraint_type = 'FOREIGN KEY'
) = 0, 'ALTER TABLE donations ADD CONSTRAINT fk_donations_category FOREIGN KEY (food_category_id) REFERENCES food_categories(id) ON DELETE SET NULL', 'SELECT 1');
PREPARE migration_stmt FROM @ddl;
EXECUTE migration_stmt;
DEALLOCATE PREPARE migration_stmt;

-- Add chk_donations_quantity_positive only if it is missing.
SET @ddl = IF((
    SELECT COUNT(*) FROM information_schema.table_constraints
    WHERE constraint_schema = DATABASE()
      AND table_name = 'donations'
      AND constraint_name = 'chk_donations_quantity_positive'
      AND constraint_type = 'CHECK'
) = 0, 'ALTER TABLE donations ADD CONSTRAINT chk_donations_quantity_positive CHECK (quantity_value IS NULL OR (quantity_value > 0 AND quantity_value <= 100000))', 'SELECT 1');
PREPARE migration_stmt FROM @ddl;
EXECUTE migration_stmt;
DEALLOCATE PREPARE migration_stmt;

-- Add chk_donations_quantity_unit only if it is missing.
SET @ddl = IF((
    SELECT COUNT(*) FROM information_schema.table_constraints
    WHERE constraint_schema = DATABASE()
      AND table_name = 'donations'
      AND constraint_name = 'chk_donations_quantity_unit'
      AND constraint_type = 'CHECK'
) = 0, 'ALTER TABLE donations ADD CONSTRAINT chk_donations_quantity_unit CHECK (quantity_unit IS NULL OR quantity_unit IN (''meals'', ''kg'', ''items'', ''litres''))', 'SELECT 1');
PREPARE migration_stmt FROM @ddl;
EXECUTE migration_stmt;
DEALLOCATE PREPARE migration_stmt;

-- Add chk_donations_quantity_pair only if it is missing.
SET @ddl = IF((
    SELECT COUNT(*) FROM information_schema.table_constraints
    WHERE constraint_schema = DATABASE()
      AND table_name = 'donations'
      AND constraint_name = 'chk_donations_quantity_pair'
      AND constraint_type = 'CHECK'
) = 0, 'ALTER TABLE donations ADD CONSTRAINT chk_donations_quantity_pair CHECK ((quantity_value IS NULL) = (quantity_unit IS NULL))', 'SELECT 1');
PREPARE migration_stmt FROM @ddl;
EXECUTE migration_stmt;
DEALLOCATE PREPARE migration_stmt;

-- Add chk_donations_diet_type only if it is missing.
SET @ddl = IF((
    SELECT COUNT(*) FROM information_schema.table_constraints
    WHERE constraint_schema = DATABASE()
      AND table_name = 'donations'
      AND constraint_name = 'chk_donations_diet_type'
      AND constraint_type = 'CHECK'
) = 0, 'ALTER TABLE donations ADD CONSTRAINT chk_donations_diet_type CHECK (diet_type IS NULL OR diet_type IN (''vegan'', ''vegetarian'', ''non_vegetarian'', ''mixed''))', 'SELECT 1');
PREPARE migration_stmt FROM @ddl;
EXECUTE migration_stmt;
DEALLOCATE PREPARE migration_stmt;

-- Add chk_donations_storage only if it is missing.
SET @ddl = IF((
    SELECT COUNT(*) FROM information_schema.table_constraints
    WHERE constraint_schema = DATABASE()
      AND table_name = 'donations'
      AND constraint_name = 'chk_donations_storage'
      AND constraint_type = 'CHECK'
) = 0, 'ALTER TABLE donations ADD CONSTRAINT chk_donations_storage CHECK (storage_condition IS NULL OR storage_condition IN (''room_temp'', ''refrigerated'', ''frozen'', ''hot''))', 'SELECT 1');
PREPARE migration_stmt FROM @ddl;
EXECUTE migration_stmt;
DEALLOCATE PREPARE migration_stmt;

-- Add chk_donations_prepared_before_expiry only if it is missing.
SET @ddl = IF((
    SELECT COUNT(*) FROM information_schema.table_constraints
    WHERE constraint_schema = DATABASE()
      AND table_name = 'donations'
      AND constraint_name = 'chk_donations_prepared_before_expiry'
      AND constraint_type = 'CHECK'
) = 0, 'ALTER TABLE donations ADD CONSTRAINT chk_donations_prepared_before_expiry CHECK (prepared_at IS NULL OR expires_at IS NULL OR expires_at > prepared_at)', 'SELECT 1');
PREPARE migration_stmt FROM @ddl;
EXECUTE migration_stmt;
DEALLOCATE PREPARE migration_stmt;

-- Backfill diet_type only where it has not already been set.
UPDATE donations SET diet_type = CASE
    WHEN is_Non_Veg = 1 AND (is_vegetarian = 1 OR is_vegan = 1) THEN 'mixed'
    WHEN is_Non_Veg = 1 THEN 'non_vegetarian'
    WHEN is_vegan = 1 THEN 'vegan'
    WHEN is_vegetarian = 1 THEN 'vegetarian'
    ELSE NULL
END
WHERE diet_type IS NULL;

-- Create the expiry index only if it is missing.
SET @ddl = IF((
    SELECT COUNT(*) FROM information_schema.statistics
    WHERE table_schema = DATABASE()
      AND table_name = 'donations'
      AND index_name = 'idx_donations_status_expires'
) = 0,
'CREATE INDEX idx_donations_status_expires ON donations (status, expires_at)',
'SELECT 1');
PREPARE migration_stmt FROM @ddl;
EXECUTE migration_stmt;
DEALLOCATE PREPARE migration_stmt;
