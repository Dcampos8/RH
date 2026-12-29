USE [CHECADOR];
GO
IF DB_NAME()=N'CHECADOR' AND OBJECT_ID(N'dbo.rh_mobile_request',N'U') IS NULL
BEGIN
    CREATE TABLE dbo.rh_mobile_request (
        uuid char(32) PRIMARY KEY, emp int NOT NULL REFERENCES dbo.hr_employee(id),
        work_day date NOT NULL, reason nvarchar(1000) NOT NULL,
        created_utc datetime2 NOT NULL DEFAULT SYSUTCDATETIME(),
        cloud bit NOT NULL DEFAULT 0, delivered bit NOT NULL DEFAULT 0,
        answer nvarchar(1000), actor_id int, actor nvarchar(256), answered_utc datetime2
    );
    CREATE INDEX IX_mobile_requests ON dbo.rh_mobile_request(emp,created_utc);
END;
