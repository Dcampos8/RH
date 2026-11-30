USE [CHECADOR];
GO
IF COL_LENGTH(N'dbo.rh_user_permissions', N'interviews_view') IS NULL
    ALTER TABLE dbo.rh_user_permissions ADD interviews_view bit NOT NULL DEFAULT (0);
IF COL_LENGTH(N'dbo.rh_user_permissions', N'interviews_manage') IS NULL
    ALTER TABLE dbo.rh_user_permissions ADD interviews_manage bit NOT NULL DEFAULT (0);
GO
USE [ADMP24];
GO
IF COL_LENGTH(N'dbo.rh_entrevistas', N'rh_periodo_id') IS NULL
    ALTER TABLE dbo.rh_entrevistas ADD rh_periodo_id bigint NULL;
IF COL_LENGTH(N'dbo.rh_vacante_periodos', N'rh_datos_cierre') IS NULL
    ALTER TABLE dbo.rh_vacante_periodos ADD rh_datos_cierre nvarchar(max) NULL;
GO
