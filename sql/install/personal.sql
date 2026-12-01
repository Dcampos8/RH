USE [ADMP24];
GO
CREATE TABLE dbo.cat_departamentos (
    [id_departamento] int PRIMARY KEY,
    [departamento] varchar(75) NOT NULL
);
GO
CREATE TABLE dbo.cat_puestos (
    [id_puesto] int PRIMARY KEY,
    [nombre] varchar(75) NOT NULL
);
GO
CREATE TABLE dbo.cat_empleados (
    [id_empleado] int PRIMARY KEY,
    [nombre] varchar(75) NOT NULL,
    [id_departamento] int NOT NULL,
    [id_puesto] int NOT NULL,
    [RFC] varchar(13) NOT NULL,
    [fecha_ingreso_t] datetime NOT NULL,
    [estatus] varchar(1) NOT NULL,
    [licencia] varchar(20) NULL,
    [licencia_tipo] varchar(20) NULL,
    [tipo_empleado] int NULL,
    [apto] varchar(35) NULL
);
GO
