USE [CHECADOR];
GO
IF OBJECT_ID(N'dbo.rh_deleted_pin', N'U') IS NULL
CREATE TABLE dbo.rh_deleted_pin (
    pin varchar(30) NOT NULL PRIMARY KEY,
    deleted_at datetime2 NOT NULL DEFAULT SYSUTCDATETIME()
);
