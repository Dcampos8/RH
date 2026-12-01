USE [ADMP24];
GO
CREATE TABLE dbo.documentos_por_tipo_empleado (
    [id_tipo_documento] int PRIMARY KEY,
    [nombre_corto] varchar(15) NULL,
    [nombre] varchar(100) NULL,
    [observaciones] varchar(50) NULL,
    [oficina] varchar(1) NULL,
    [taller] varchar(1) NULL,
    [operador] varchar(1) NULL,
    [obligatorio_oficina] varchar(1) NULL,
    [obligatorio_taller] varchar(1) NULL,
    [obligatorio_operador] varchar(1) NULL
);
GO
CREATE TABLE dbo.documentos_por_empleado (
    [id_empleado] int NOT NULL,
    [id_tipo_documento] int NOT NULL,
    [nombre] varchar(100) NULL,
    [folio] varchar(40) NULL,
    [vigencia] datetime NULL,
    [archivo] varchar(255) NULL
);
GO
