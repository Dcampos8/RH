USE [CHECADOR];
GO
IF COL_LENGTH(N'dbo.rh_user_permissions', N'overtime_capture') IS NULL
    ALTER TABLE dbo.rh_user_permissions ADD overtime_capture bit NOT NULL DEFAULT (0);
IF COL_LENGTH(N'dbo.rh_user_permissions', N'overtime_review') IS NULL
    ALTER TABLE dbo.rh_user_permissions ADD overtime_review bit NOT NULL DEFAULT (0);
IF COL_LENGTH(N'dbo.rh_user_permissions', N'overtime_periods') IS NULL
    ALTER TABLE dbo.rh_user_permissions ADD overtime_periods bit NOT NULL DEFAULT (0);
IF COL_LENGTH(N'dbo.rh_user_permissions', N'overtime_department_id') IS NULL
    ALTER TABLE dbo.rh_user_permissions ADD overtime_department_id int NULL;
GO

USE [H_EXTRAS];
GO
IF OBJECT_ID(N'dbo.rh_overtime_windows', N'U') IS NULL
BEGIN
    CREATE TABLE dbo.rh_overtime_windows (
        starts_on date NOT NULL PRIMARY KEY,
        weeks_enabled tinyint NOT NULL CHECK (weeks_enabled IN (1, 2)),
        updated_by int NOT NULL,
        updated_at datetime2 NOT NULL DEFAULT SYSUTCDATETIME()
    );
END;

IF COL_LENGTH(N'dbo.horas_extras', N'rh_department_id') IS NULL
    ALTER TABLE dbo.horas_extras ADD rh_department_id int NULL;
IF COL_LENGTH(N'dbo.horas_extras', N'rh_admp_employee_id') IS NULL
    ALTER TABLE dbo.horas_extras ADD rh_admp_employee_id int NULL;
IF COL_LENGTH(N'dbo.horas_extras', N'rh_recorded_by') IS NULL
    ALTER TABLE dbo.horas_extras ADD rh_recorded_by int NULL;
IF COL_LENGTH(N'dbo.horas_extras', N'rh_review_status') IS NULL
    ALTER TABLE dbo.horas_extras ADD rh_review_status varchar(10) NULL
        CHECK (rh_review_status IN ('approved', 'rejected'));
IF COL_LENGTH(N'dbo.horas_extras', N'rh_reviewed_by') IS NULL
    ALTER TABLE dbo.horas_extras ADD rh_reviewed_by int NULL;
IF COL_LENGTH(N'dbo.horas_extras', N'rh_reviewed_at') IS NULL
    ALTER TABLE dbo.horas_extras ADD rh_reviewed_at datetime2 NULL;
GO
