USE [CHECADOR];
GO
IF COL_LENGTH(N'dbo.rh_user_permissions', N'overtime_delete') IS NULL
    ALTER TABLE dbo.rh_user_permissions ADD overtime_delete bit NOT NULL DEFAULT (0);
GO
USE [H_EXTRAS];
GO
IF COL_LENGTH(N'dbo.horas_extras', N'rh_deleted_at') IS NULL
    ALTER TABLE dbo.horas_extras ADD rh_deleted_at datetime2 NULL, rh_deleted_by int NULL;
GO
