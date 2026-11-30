USE [CHECADOR];
GO
IF COL_LENGTH(N'dbo.rh_user_permissions', N'overtime_approve') IS NULL
    ALTER TABLE dbo.rh_user_permissions ADD overtime_approve bit NOT NULL DEFAULT (0);
GO
USE [H_EXTRAS];
GO
IF COL_LENGTH(N'dbo.horas_extras', N'rh_review_reason') IS NULL
    ALTER TABLE dbo.horas_extras ADD rh_review_reason nvarchar(255) NULL;
GO
USE [CHECADOR];
GO
IF COL_LENGTH(N'dbo.rh_user_permissions', N'calendar_view') IS NULL
    ALTER TABLE dbo.rh_user_permissions ADD calendar_view bit NOT NULL DEFAULT (0);
IF COL_LENGTH(N'dbo.rh_user_permissions', N'calendar_manage') IS NULL
    ALTER TABLE dbo.rh_user_permissions ADD calendar_manage bit NOT NULL DEFAULT (0);
IF OBJECT_ID(N'dbo.rh_calendar', N'U') IS NULL
    CREATE TABLE dbo.rh_calendar (
        fecha date NOT NULL PRIMARY KEY,
        nombre nvarchar(150) NOT NULL,
        no_laborable bit NOT NULL
    );
GO
