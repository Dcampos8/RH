USE [CHECADOR];
GO
IF DB_NAME()<>N'CHECADOR' OR OBJECT_ID(N'dbo.rh_punch_history',N'U') IS NULL
BEGIN
    RAISERROR(N'Instala primero punch_history.sql en CHECADOR.',16,1);
    RETURN;
END;
SET XACT_ABORT ON;
BEGIN TRANSACTION;
IF OBJECT_ID(N'dbo.rh_punch_correction',N'U') IS NULL
BEGIN
    CREATE TABLE dbo.rh_punch_correction (
        id bigint IDENTITY PRIMARY KEY,
        punch bigint NOT NULL REFERENCES dbo.rh_punch_history(id),
        previous_time datetime2 NOT NULL,
        corrected_time datetime2 NOT NULL,
        restored bit NOT NULL,
        reason nvarchar(1000) NOT NULL,
        actor_id int NOT NULL,
        actor nvarchar(256) NOT NULL,
        created_utc datetime2 NOT NULL DEFAULT SYSUTCDATETIME(),
        CHECK(previous_time<>corrected_time),
        CHECK(LEN(LTRIM(RTRIM(reason)))>0)
    );
    CREATE INDEX IX_punch_correction ON dbo.rh_punch_correction(punch,id DESC);
END;
IF OBJECT_ID(N'dbo.rh_correction_guard',N'TR') IS NULL
    EXEC(N'CREATE TRIGGER dbo.rh_correction_guard ON dbo.rh_punch_correction
    INSTEAD OF UPDATE, DELETE AS
    BEGIN
        SET NOCOUNT ON;
        RAISERROR(N''Para revertir una aclaración agrega un nuevo registro.'',16,1);
        ROLLBACK TRANSACTION;
    END');
COMMIT TRANSACTION;
