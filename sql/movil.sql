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
COMMIT;
