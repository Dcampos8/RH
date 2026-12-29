-- Ejecutar en la base MySQL del checador antes de actualizar los archivos web.
SET @ddl = IF(EXISTS(SELECT 1 FROM information_schema.columns
    WHERE table_schema=DATABASE() AND table_name='accounts' AND column_name='emp_lastname'),
    'SELECT 1', 'ALTER TABLE accounts ADD COLUMN emp_lastname VARCHAR(255) NOT NULL DEFAULT ''''');
PREPARE rh_upgrade FROM @ddl;
EXECUTE rh_upgrade;
DEALLOCATE PREPARE rh_upgrade;
SET @ddl = IF(EXISTS(SELECT 1 FROM information_schema.statistics
    WHERE table_schema=DATABASE() AND table_name='marks' AND index_name='ix_station_live'),
    'SELECT 1', 'CREATE INDEX ix_station_live ON marks(site,modo,punch_time)');
PREPARE rh_upgrade FROM @ddl;
EXECUTE rh_upgrade;
DEALLOCATE PREPARE rh_upgrade;
