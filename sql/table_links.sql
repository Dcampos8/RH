USE [CHECADOR];
GO
IF OBJECT_ID(N'dbo.rh_table_links', N'U') IS NULL
    CREATE TABLE dbo.rh_table_links (
        source_key varchar(128) NOT NULL PRIMARY KEY,
        table_name varchar(128) NOT NULL
    );
GO
