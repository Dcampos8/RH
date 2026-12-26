USE [CHECADOR];
GO
IF OBJECT_ID('dbo.rh_payroll_settings','U') IS NULL
BEGIN
    CREATE TABLE dbo.rh_payroll_settings (
        id int PRIMARY KEY CHECK(id=1),
        start_day int NOT NULL CHECK(start_day BETWEEN 1 AND 7)
    );
    INSERT dbo.rh_payroll_settings VALUES(1,5);
END;
GO
IF OBJECT_ID('dbo.rh_payroll','U') IS NULL
CREATE TABLE dbo.rh_payroll (
    starts date NOT NULL PRIMARY KEY,
    ends date NOT NULL,
    revision int NOT NULL,
    payload nvarchar(max) NOT NULL,
    closed_by int NULL,
    closed_at datetime2 NULL,
    CONSTRAINT CK_rh_payroll_dates CHECK (ends >= starts)
);
GO
IF COL_LENGTH('dbo.rh_user_permissions','payroll_manage') IS NULL
    ALTER TABLE dbo.rh_user_permissions ADD payroll_manage bit NOT NULL DEFAULT 0;
IF COL_LENGTH('dbo.rh_user_permissions','payroll_close') IS NULL
    ALTER TABLE dbo.rh_user_permissions ADD payroll_close bit NOT NULL DEFAULT 0;
GO
