USE [CHECADOR];
GO
CREATE TABLE dbo.hr_department (id int IDENTITY PRIMARY KEY, dept_name nvarchar(100) NOT NULL);
CREATE TABLE dbo.hr_employee (
 id int IDENTITY PRIMARY KEY, emp_pin varchar(30) NOT NULL UNIQUE, emp_code varchar(30) NULL, emp_firstname nvarchar(100) NOT NULL,
 emp_lastname nvarchar(100) NULL, emp_active bit NOT NULL DEFAULT(1), emp_dept int NULL REFERENCES dbo.hr_department(id)
);
CREATE TABLE dbo.att_terminal (id int IDENTITY PRIMARY KEY, terminal_name nvarchar(100) NOT NULL, terminal_tcpip varchar(45) NULL);
CREATE TABLE dbo.att_punches (
 id bigint IDENTITY PRIMARY KEY, emp_id int NOT NULL REFERENCES dbo.hr_employee(id), punch_time datetime2 NOT NULL,
 workcode varchar(30) NULL, workstate varchar(30) NULL, terminal_id int NULL REFERENCES dbo.att_terminal(id), punch_type varchar(30) NULL
);
CREATE INDEX IX_att_punches_time ON dbo.att_punches(punch_time, id);
CREATE TABLE dbo.att_shift (id int IDENTITY PRIMARY KEY, shift_name nvarchar(100) NOT NULL, shift_start datetime NOT NULL, shift_end datetime NOT NULL);
CREATE TABLE dbo.att_day_details (id int IDENTITY PRIMARY KEY, employee_id int NOT NULL, att_date date NOT NULL, shift_ID int NULL, sortindex int NOT NULL DEFAULT(0));
GO
