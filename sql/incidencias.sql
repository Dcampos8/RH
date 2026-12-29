USE [CHECADOR];
GO
IF DB_NAME()<>N'CHECADOR' RETURN;
SET XACT_ABORT ON;
BEGIN TRANSACTION;
IF OBJECT_ID(N'dbo.rh_attendance_incident',N'U') IS NULL
BEGIN
    CREATE TABLE dbo.rh_attendance_incident (
        id bigint IDENTITY PRIMARY KEY,
        emp int NOT NULL REFERENCES dbo.hr_employee(id),
        work_day date NOT NULL,
        kind varchar(20) NOT NULL CHECK(kind IN ('falta','retardo','permiso','incapacidad')),
        reason nvarchar(1000) NOT NULL,
        actor nvarchar(256) NOT NULL, actor_id int NOT NULL,
        created_utc datetime2 NOT NULL DEFAULT SYSUTCDATETIME(),
        canceled_utc datetime2 NULL, canceled_by nvarchar(256) NULL,
        canceled_id int NULL, cancel_reason nvarchar(1000) NULL
    );
    CREATE INDEX IX_incident_day ON dbo.rh_attendance_incident(emp,work_day);
END;
IF COL_LENGTH('dbo.rh_user_permissions','incident_manage') IS NULL
    ALTER TABLE dbo.rh_user_permissions ADD incident_manage bit NOT NULL DEFAULT 0;
COMMIT;
