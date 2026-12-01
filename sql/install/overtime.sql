USE [H_EXTRAS];
GO
CREATE TABLE dbo.horas_extras (
 id int IDENTITY PRIMARY KEY, id_empleado int NULL, fecha date NULL, hora_inicio time NULL, hora_fin time NULL,
 horas decimal(5,2) NULL, motivo varchar(255) NULL, area varchar(50) NULL, usuario_registro varchar(50) NULL,
 fecha_registro datetime NULL, nombre_empleado varchar(150) NULL, monto decimal(10,2) NOT NULL
);
GO
