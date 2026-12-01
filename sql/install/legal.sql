USE [ADMP24];
GO
CREATE TABLE dbo.notificaciones_legales (
    [id_notificacion] int IDENTITY PRIMARY KEY,
    [expediente] varchar(50) NOT NULL,
    [tipo_juicio] varchar(100) NULL,
    [demandante] varchar(255) NULL,
    [demandado] varchar(255) NULL,
    [fecha_registro] datetime NULL,
    [usuario_registro] int NULL,
    [estatus] varchar(20) NULL,
    [fecha_notificacion] date NULL,
    [motivo] varchar(max) NULL,
    [autoridad_juzgado] varchar(255) NULL,
    [archivo] nvarchar(255) NULL
);
GO
