-- Ejecutar una sola vez en la base MySQL del checador existente.
ALTER TABLE marks ADD COLUMN distance_m DOUBLE NULL,
 ADD COLUMN radius_m INT NULL, ADD COLUMN accuracy_m DOUBLE NULL;
