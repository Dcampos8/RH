USE CHECADOR;
GO

IF OBJECT_ID(N'dbo.rh_credentials_telegram', N'U') IS NULL
BEGIN
    CREATE TABLE dbo.rh_credentials_telegram (
        id tinyint NOT NULL PRIMARY KEY CHECK (id = 1),
        enabled bit NOT NULL DEFAULT 0,
        bot_token varchar(255) NOT NULL DEFAULT '',
        chat_id varchar(32) NOT NULL DEFAULT '',
        additional_chat_ids varchar(max) NOT NULL DEFAULT '',
        portal_url varchar(2048) NOT NULL DEFAULT ''
    );
    INSERT INTO dbo.rh_credentials_telegram (id) VALUES (1);
END;
GO

IF COL_LENGTH(N'dbo.rh_credentials_telegram', N'additional_chat_ids') IS NULL
    ALTER TABLE dbo.rh_credentials_telegram ADD additional_chat_ids varchar(max) NOT NULL DEFAULT '';
GO

IF COL_LENGTH(N'dbo.rh_credentials_telegram', N'update_offset') IS NULL
    ALTER TABLE dbo.rh_credentials_telegram ADD update_offset bigint NOT NULL DEFAULT 0;
GO
