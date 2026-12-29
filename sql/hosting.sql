-- Importar en una base MySQL/MariaDB exclusiva para el checador.
CREATE TABLE IF NOT EXISTS sites (
 id INT PRIMARY KEY, nombre VARCHAR(80) NOT NULL, lat DOUBLE NOT NULL, lon DOUBLE NOT NULL,
 radio INT NOT NULL, gps BOOLEAN NOT NULL, qr BOOLEAN NOT NULL, tablet BOOLEAN NOT NULL,
 revision VARCHAR(64), pairing CHAR(64), pair_until DATETIME, station CHAR(64)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS accounts (
 employee_id INT PRIMARY KEY, emp VARCHAR(30) NOT NULL, emp_firstname VARCHAR(100) NOT NULL, emp_lastname VARCHAR(255) NOT NULL DEFAULT '',
 site INT NOT NULL, pin VARCHAR(255) COLLATE utf8mb4_bin NOT NULL,
 token CHAR(64), vence DATETIME, fallos INT DEFAULT 0, bloqueo DATETIME,
 active BOOLEAN NOT NULL, INDEX(emp), INDEX(token), FOREIGN KEY(site) REFERENCES sites(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS marks (
 uuid CHAR(32) PRIMARY KEY, emp INT NOT NULL, pin VARCHAR(30) NOT NULL, site INT NOT NULL,
 punch_time DATETIME NOT NULL, movimiento TINYINT NOT NULL, modo VARCHAR(10) NOT NULL,
 lat DOUBLE, lon DOUBLE, foto MEDIUMTEXT, received DATETIME, attempted DATETIME,
 distance_m DOUBLE, radius_m INT, accuracy_m DOUBLE,
 INDEX(emp,punch_time), INDEX(received,attempted,punch_time), INDEX ix_station_live(site,modo,punch_time)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS bridge_state (
 id INT PRIMARY KEY, updated DATETIME, digest CHAR(64)
) ENGINE=InnoDB;
INSERT IGNORE INTO bridge_state(id) VALUES(1);
