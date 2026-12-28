USE [CHECADOR];
GO
SET XACT_ABORT ON;
BEGIN TRANSACTION;
IF OBJECT_ID(N'dbo.rh_site', N'U') IS NULL
CREATE TABLE dbo.rh_site (
 id int IDENTITY PRIMARY KEY, nombre nvarchar(80) NOT NULL UNIQUE,
 lat float NOT NULL, lon float NOT NULL, radio int NOT NULL,
 gps bit NOT NULL, qr bit NOT NULL, tablet bit NOT NULL,
 pairing char(64), pair_until datetime2, station char(64)
);
IF OBJECT_ID(N'dbo.rh_mobile', N'U') IS NULL
CREATE TABLE dbo.rh_mobile (
 emp int PRIMARY KEY, site int NOT NULL REFERENCES dbo.rh_site(id),
 clave varchar(255) NOT NULL, token char(64), vence datetime2,
 fallos int NOT NULL DEFAULT 0, bloqueo datetime2
);
IF OBJECT_ID(N'dbo.rh_evidence', N'U') IS NULL
CREATE TABLE dbo.rh_evidence (
 punch bigint PRIMARY KEY, site int NOT NULL REFERENCES dbo.rh_site(id),
 modo varchar(10) NOT NULL, movimiento int NOT NULL, lat float, lon float, foto varchar(max)
);
IF COL_LENGTH('dbo.rh_evidence','distance_m') IS NULL
ALTER TABLE dbo.rh_evidence ADD distance_m float NULL, radius_m int NULL, accuracy_m float NULL;
IF OBJECT_ID(N'dbo.rh_cloud_receipt', N'U') IS NULL
CREATE TABLE dbo.rh_cloud_receipt (
 uuid char(32) PRIMARY KEY, punch bigint NOT NULL UNIQUE,
 imported datetime2 NOT NULL DEFAULT SYSUTCDATETIME()
);
IF OBJECT_ID(N'dbo.rh_cloud_status', N'U') IS NULL
CREATE TABLE dbo.rh_cloud_status (
 id int PRIMARY KEY, checked_at datetime2, pending int, rejected int
);
COMMIT;
