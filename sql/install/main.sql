USE [CHECADOR];
GO
CREATE TABLE dbo.sys_user (id int IDENTITY PRIMARY KEY, username nvarchar(100) NOT NULL UNIQUE, user_pwd nvarchar(255) NOT NULL);
CREATE TABLE dbo.sys_logs_auditoria (id bigint IDENTITY PRIMARY KEY, fecha_registro datetime2 NOT NULL, usuario_accion nvarchar(100) NULL, accion varchar(100) NOT NULL, detalles_nuevos nvarchar(max) NULL, ip_maquina varchar(45) NULL);
GO
