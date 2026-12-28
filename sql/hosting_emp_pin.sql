-- Ejecutar una sola vez en MySQL sobre la tabla original accounts(emp,pin,clave).
-- Solo se renombran columnas. No se toca marks ni se escriben códigos en claro.
ALTER TABLE accounts
  CHANGE COLUMN emp employee_id INT NOT NULL,
  CHANGE COLUMN pin emp VARCHAR(30) NOT NULL,
  CHANGE COLUMN clave pin VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL;
SELECT emp, emp_firstname, employee_id, active,
       CASE WHEN LEFT(pin,4)='ec1:' THEN 'Sincronizado' ELSE 'Actualizar puente' END AS estado_codigo
FROM accounts ORDER BY employee_id;
