USE [CHECADOR];
GO
IF COL_LENGTH(N'dbo.rh_user_permissions', N'videos_view') IS NULL
    ALTER TABLE dbo.rh_user_permissions ADD videos_view bit NOT NULL DEFAULT (0);
GO
