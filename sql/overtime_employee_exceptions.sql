USE [CHECADOR];
GO
IF OBJECT_ID(N'dbo.rh_overtime_employee_exceptions', N'U') IS NULL
    CREATE TABLE dbo.rh_overtime_employee_exceptions (
        user_id int NOT NULL,
        employee_id int NOT NULL,
        PRIMARY KEY (user_id, employee_id)
    );
GO
