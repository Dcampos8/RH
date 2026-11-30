USE [H_EXTRAS];
GO
IF OBJECT_ID(N'dbo.rh_overtime_department_windows', N'U') IS NULL
BEGIN
    CREATE TABLE dbo.rh_overtime_department_windows (
        department_id int NOT NULL,
        starts_on date NOT NULL,
        start_weekday tinyint NOT NULL CHECK (start_weekday BETWEEN 1 AND 7),
        weeks_enabled tinyint NOT NULL CHECK (weeks_enabled IN (1, 2)),
        updated_by int NOT NULL,
        updated_at datetime2 NOT NULL DEFAULT SYSUTCDATETIME(),
        PRIMARY KEY (department_id, starts_on)
    );
END;
GO
