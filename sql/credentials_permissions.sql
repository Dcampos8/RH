USE [CHECADOR];
GO
IF COL_LENGTH(N'dbo.rh_user_permissions', N'credentials_view') IS NULL
    ALTER TABLE dbo.rh_user_permissions ADD credentials_view bit NOT NULL DEFAULT (0);
GO
