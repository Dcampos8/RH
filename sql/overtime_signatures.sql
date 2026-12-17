USE [H_EXTRAS];
GO
IF OBJECT_ID(N'dbo.rh_overtime_signatures', N'U') IS NULL
    CREATE TABLE dbo.rh_overtime_signatures (
        area varchar(20) NOT NULL PRIMARY KEY,
        first_signature nvarchar(160) NOT NULL,
        second_signature nvarchar(160) NOT NULL
    );
GO
