USE [ADMP24];
GO
CREATE TABLE dbo.rh_entrevistas (
    [id] int IDENTITY PRIMARY KEY,
    [nombre] varchar(100) NOT NULL,
    [puesto] varchar(100) NOT NULL,
    [fecha_entrevista] date NOT NULL,
    [estatus] varchar(150) NULL,
    [comentarios] text NULL,
    [creado_en] datetime NULL,
    [telefono] varchar(20) NULL,
    [recomendado_por] varchar(150) NULL,
    [fecha_contratacion] date NULL,
    [motivo_rechazo] varchar(150) NULL,
    [medio_postulacion] varchar(100) NULL
);
GO
CREATE TABLE dbo.rh_entrevistas_comentarios (
    [id] int IDENTITY PRIMARY KEY,
    [id_aspirante] int NOT NULL,
    [comentario] text NOT NULL,
    [fecha_registro] datetime NULL
);
GO
CREATE TABLE dbo.rh_entrevistas_log (
    [id] int IDENTITY PRIMARY KEY,
    [id_aspirante] int NOT NULL,
    [campo_cambiado] varchar(100) NOT NULL,
    [valor_anterior] varchar(150) NULL,
    [valor_nuevo] varchar(150) NULL,
    [fecha_movimiento] datetime NULL
);
GO
CREATE TABLE dbo.rh_vacantes (
    [id] int IDENTITY PRIMARY KEY,
    [nombre_puesto] varchar(100) NOT NULL,
    [estatus] varchar(50) NOT NULL,
    [fecha_creacion] date NULL,
    [fecha_cierre] date NULL,
    [departamento] nvarchar(100) NULL,
    [numero_posiciones] int NOT NULL,
    [dias_para_cubrir] int NULL,
    [fecha_requisicion] date NULL,
    [reclutador] nvarchar(150) NULL,
    [salario] decimal(18,2) NULL,
    [comentarios] nvarchar(500) NULL,
    [fecha_vencimiento] date NULL
);
GO
CREATE TABLE dbo.rh_vacante_periodos (
    [id] bigint IDENTITY PRIMARY KEY,
    [id_vacante] int NOT NULL,
    [fecha_inicio] datetime2 NOT NULL,
    [fecha_cierre] datetime2 NULL,
    [id_grupo] int NULL
);
GO
