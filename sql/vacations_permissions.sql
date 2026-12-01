USE [CHECADOR];
GO
IF COL_LENGTH(N'dbo.rh_user_permissions', N'vacations_view') IS NULL
    ALTER TABLE dbo.rh_user_permissions ADD vacations_view bit NOT NULL DEFAULT (0);
GO
