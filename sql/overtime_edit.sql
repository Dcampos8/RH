USE [CHECADOR];
GO
IF COL_LENGTH(N'dbo.rh_user_permissions', N'overtime_edit') IS NULL
    ALTER TABLE dbo.rh_user_permissions ADD overtime_edit bit NOT NULL DEFAULT (0);
GO
