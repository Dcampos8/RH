USE [CHECADOR];
GO
IF COL_LENGTH(N'dbo.rh_user_permissions', N'vacations_view') IS NULL
    ALTER TABLE dbo.rh_user_permissions ADD vacations_view bit NOT NULL DEFAULT (0);
GO
USE [CHECADOR];
GO
IF COL_LENGTH(N'dbo.rh_user_permissions', N'vacations_manage') IS NULL
    ALTER TABLE dbo.rh_user_permissions ADD vacations_manage bit NOT NULL DEFAULT (0);
IF OBJECT_ID(N'dbo.rh_vacation_opening', N'U') IS NULL
    CREATE TABLE dbo.rh_vacation_opening (
        employee_id int NOT NULL, period int NOT NULL, cutoff date NOT NULL,
        entitled int NOT NULL CHECK (entitled >= 0), enjoyed int NOT NULL CHECK (enjoyed >= 0),
        paid int NOT NULL CHECK (paid >= 0), remaining int NOT NULL CHECK (remaining >= 0),
        created_by int NOT NULL, created_at datetime2 NOT NULL DEFAULT SYSUTCDATETIME(),
        PRIMARY KEY(employee_id, period)
    );
IF OBJECT_ID(N'dbo.rh_vacation_movements', N'U') IS NULL
    CREATE TABLE dbo.rh_vacation_movements (
        id int IDENTITY PRIMARY KEY, employee_id int NOT NULL, period int NOT NULL,
        starts_on date NOT NULL, ends_on date NOT NULL,
        days int NOT NULL CHECK(days > 0),
        status varchar(12) NOT NULL CHECK(status IN ('programada','gozada','pagada','cancelada')),
        created_by int NOT NULL, created_at datetime2 NOT NULL DEFAULT SYSUTCDATETIME(),
        updated_by int NULL, updated_at datetime2 NULL,
        CHECK(ends_on >= starts_on),
        FOREIGN KEY(employee_id, period) REFERENCES dbo.rh_vacation_opening(employee_id, period)
    );
GO
