USE [ADMP24];
GO
CREATE TABLE dbo.vacaciones_periodos (
    [id_empleado] int NOT NULL,
    [anio] int NOT NULL,
    [inicio_solicitado] datetime NOT NULL,
    [fin_solicitado] datetime NOT NULL,
    [dias_solicitados] int NOT NULL,
    [inicio_autorizado] datetime NULL,
    [fin_autorizado] datetime NULL,
    [dias_autorizados] int NULL,
    [estatus] varchar(1) NOT NULL,
    [motivo_cancelacion] varchar(200) NULL,
    [id_autoriza] int NULL,
    [fecha_autoriza] datetime NULL,
    [fecha_regreso] datetime NULL,
    [fecha_solicitud] datetime NULL,
    [tipo_vacaciones] varchar(10) NOT NULL,
    [dias_gozar] int NULL,
    [dias_pagar] int NULL
);
GO
CREATE TABLE dbo.vacaciones_saldos (
    [id_empleado] int NOT NULL,
    [saldo_pendiente_pen] int NULL,
    [anio_vigente] int NULL
);
GO
CREATE TABLE dbo.vacaciones_pagos (
    [id_empleado] int NULL,
    [anio] int NULL,
    [fecha_pago] datetime NULL,
    [monto_pago] decimal(18,2) NULL,
    [observaciones] varchar(250) NULL,
    [id_ingreso] varchar(25) NULL,
    [fecha_ingreso] datetime NULL
);
GO
