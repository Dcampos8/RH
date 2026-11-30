USE [CHECADOR];
GO
IF OBJECT_ID(N'dbo.rh_attendance_settings', N'U') IS NULL
BEGIN
    CREATE TABLE dbo.rh_attendance_settings (
        id tinyint NOT NULL PRIMARY KEY CHECK (id = 1),
        grace_minutes smallint NOT NULL CHECK (grace_minutes BETWEEN 0 AND 1440)
    );
    INSERT INTO dbo.rh_attendance_settings (id, grace_minutes) VALUES (1, 10);
END;
GO
