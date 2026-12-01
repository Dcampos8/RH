USE [ADMP24];
GO
IF COL_LENGTH('dbo.vacaciones_periodos','rh_solicitud_id') IS NULL
    ALTER TABLE dbo.vacaciones_periodos ADD rh_solicitud_id uniqueidentifier NULL;
IF COL_LENGTH('dbo.vacaciones_pagos','rh_dias_pagados') IS NULL
    ALTER TABLE dbo.vacaciones_pagos ADD rh_dias_pagados int NULL;
IF COL_LENGTH('dbo.vacaciones_saldos','rh_correspondientes') IS NULL
    ALTER TABLE dbo.vacaciones_saldos ADD rh_correspondientes int NULL, rh_gozados_iniciales int NULL,
        rh_pagados_iniciales int NULL, rh_fecha_corte date NULL;
GO
IF OBJECT_ID(N'dbo.rh_vacaciones_dias_gozados', N'U') IS NULL
    CREATE TABLE dbo.rh_vacaciones_dias_gozados (
        solicitud_id uniqueidentifier NOT NULL,
        fecha date NOT NULL,
        registrado_por int NOT NULL,
        registrado_en datetime2 NOT NULL DEFAULT SYSUTCDATETIME(),
        PRIMARY KEY (solicitud_id, fecha)
    );
GO
USE [ADMP24];
GO
IF COL_LENGTH('dbo.vacaciones_periodos','rh_observaciones') IS NULL
    ALTER TABLE dbo.vacaciones_periodos ADD rh_observaciones nvarchar(250) NULL;
IF COL_LENGTH('dbo.vacaciones_periodos','rh_disponibles_formato') IS NULL
    ALTER TABLE dbo.vacaciones_periodos ADD rh_disponibles_formato int NULL;
GO
