CREATE TABLE IF NOT EXISTS mobile_requests (
 uuid CHAR(32) PRIMARY KEY, emp INT NOT NULL, employee_number VARCHAR(30) NOT NULL,
 work_day DATE NOT NULL, reason VARCHAR(500) NOT NULL, created_utc DATETIME NOT NULL,
 received DATETIME, answer VARCHAR(500), answered_utc DATETIME,
 INDEX(emp,created_utc), INDEX(received,created_utc)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS mobile_history (
 emp INT PRIMARY KEY, employee_number VARCHAR(30) NOT NULL, entries MEDIUMTEXT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
