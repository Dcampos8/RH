"""Puente de sincronización SQL Server <-> ZKTeco F19. Sin funciones de reporte."""
from __future__ import annotations

import os
import sys
import argparse
from collections import Counter
from datetime import datetime, timezone

import pyodbc
from zk import ZK


def sql_connection():
    server = os.getenv("CHECADOR_SQL_SERVER", r"192.168.10.38\COMPAC")
    database = os.getenv("CHECADOR_SQL_DATABASE", "CHECADOR")
    user = os.getenv("CHECADOR_SQL_USER", "")
    password = os.getenv("CHECADOR_SQL_PASSWORD", "")
    driver = os.getenv("CHECADOR_SQL_DRIVER", "ODBC Driver 18 for SQL Server")
    if user:
        auth = f"UID={user};PWD={password};"
    else:
        auth = "Trusted_Connection=yes;"
    return pyodbc.connect(
        f"DRIVER={{{driver}}};SERVER={server};DATABASE={database};{auth}"
        "Encrypt=no;TrustServerCertificate=yes;Connection Timeout=8;"
    )


def allocate_id(cursor, table: str) -> tuple[bool, int | None]:
    cursor.execute("SELECT COLUMNPROPERTY(OBJECT_ID(?), 'id', 'IsIdentity')", table)
    identity = cursor.fetchone()[0] == 1
    if identity:
        return True, None
    # Bloquea el rango mientras dura la transacción, para evitar IDs duplicados.
    cursor.execute(f"SELECT COALESCE(MAX(id), 0) + 1 FROM {table} WITH (UPDLOCK, HOLDLOCK)")
    return False, int(cursor.fetchone()[0])


def audit(cursor, action: str, details: str, actor_id: int | None):
    if actor_id is None:
        username = "Sincronizador automático"
    else:
        cursor.execute("SELECT username FROM dbo.sys_user WHERE id = ?", actor_id)
        row = cursor.fetchone()
        username = str(row[0]) if row else "Sincronizador"
    identity, next_id = allocate_id(cursor, "dbo.sys_logs_auditoria")
    fields = ["fecha_registro", "usuario_accion", "accion", "detalles_nuevos", "ip_maquina"]
    values = [datetime.now(timezone.utc).replace(tzinfo=None), username, action,
              details[:2000], os.getenv("COMPUTERNAME", "CHECADOR-SYNC")]
    if not identity:
        fields.insert(0, "id")
        values.insert(0, next_id)
    cursor.execute(
        f"INSERT INTO dbo.sys_logs_auditoria ({', '.join('[' + f + ']' for f in fields)}) "
        f"VALUES ({', '.join('?' for _ in fields)})", values,
    )


def main(actor_id: int | None, scheduled: bool, repair_pin: str | None = None) -> int:
    lock_connection = None
    device = None
    try:
        lock_connection = sql_connection()
        lock_cursor = lock_connection.cursor()
        lock_cursor.execute("SET NOCOUNT ON; DECLARE @r int; EXEC @r = sp_getapplock @Resource=N'RH_F19_SYNC', @LockMode='Exclusive', @LockOwner='Session', @LockTimeout=0; SELECT @r")
        if int(lock_cursor.fetchone()[0]) < 0:
            print("SKIP: ya hay una sincronización en curso.")
            return 0
        lock_cursor.execute("SELECT device_ip, device_port, device_password, auto_enabled, interval_minutes, next_run_at FROM dbo.rh_sync_config WHERE id = 1")
        settings = lock_cursor.fetchone()
        if settings is None:
            raise RuntimeError("No existe configuración. Ejecuta sql/sync_config.sql.")
        device_ip, device_port, device_password, auto_enabled, interval_minutes, next_run = settings
        if scheduled:
            now = datetime.now(timezone.utc).replace(tzinfo=None)
            if not auto_enabled or (next_run is not None and next_run > now):
                print("SKIP: sincronización automática desactivada o todavía no toca.")
                return 0
            lock_cursor.execute("UPDATE dbo.rh_sync_config SET last_run_at=SYSUTCDATETIME(), next_run_at=DATEADD(minute, interval_minutes, SYSUTCDATETIME()) WHERE id=1")
            lock_connection.commit()
        client = ZK(str(device_ip), port=int(device_port), timeout=10, password=int(device_password),
                    force_udp=False, ommit_ping=True)
        device = client.connect()
        # Keep the import date aligned with the local clock sent to the terminal.
        local_now = datetime.now().replace(microsecond=0)
        try:
            if device.set_time(local_now) is False:
                raise RuntimeError("el terminal rechazó el ajuste")
            clock_status = f"reloj ajustado a {local_now:%Y-%m-%d %H:%M:%S}"
        except Exception as clock_error:
            clock_status = f"no se pudo ajustar la hora del reloj ({clock_error})"
        terminal_users = device.get_users() or []
        attendance = device.get_attendance() or []
        sync_day = local_now.date()
        by_pin = {str(getattr(u, "user_id", "")).strip(): u for u in terminal_users}

        with sql_connection() as connection:
            cursor = connection.cursor()
            cursor.execute("SELECT id, emp_pin, emp_code, emp_firstname, emp_lastname, emp_active FROM dbo.hr_employee")
            employees = cursor.fetchall()
            by_db_pin = {str(row.emp_pin).strip(): row for row in employees}
            is_identity, next_emp_id = allocate_id(cursor, "dbo.hr_employee")

            imported_users = 0
            excluded = set()
            cursor.execute("SELECT OBJECT_ID('dbo.rh_deleted_pin','U')")
            if cursor.fetchone()[0] is not None:
                cursor.execute("SELECT pin FROM dbo.rh_deleted_pin")
                excluded = {str(row[0]).strip().lstrip('0') or '0' for row in cursor.fetchall()}
            for user in terminal_users:
                pin = str(getattr(user, "user_id", "")).strip()
                if (pin.lstrip('0') or '0') in excluded:
                    continue
                if not pin.isdigit() or int(pin) > 2147483647 or pin in by_db_pin:
                    continue
                # hr_employee.emp_pin es INT; registros sin PIN numérico no se
                # insertan automáticamente para evitar asignaciones ambiguas.
                name = str(getattr(user, "name", "") or "Usuario reloj").strip()
                parts = name.split(maxsplit=1)
                first_name = parts[0][:128] if parts else "Usuario"
                last_name = parts[1][:128] if len(parts) > 1 else "Reloj"
                fields = ["emp_pin", "emp_code", "emp_firstname", "emp_lastname", "emp_active"]
                values = [int(pin), pin[:128], first_name, last_name, 1]
                if not is_identity:
                    fields.insert(0, "id")
                    values.insert(0, next_emp_id)
                    next_emp_id += 1
                cursor.execute(
                    f"INSERT INTO dbo.hr_employee ({', '.join('[' + f + ']' for f in fields)}) "
                    f"VALUES ({', '.join('?' for _ in fields)})", values,
                )
                imported_users += 1

            repaired_users = 0
            if repair_pin is not None:
                employee = by_db_pin.get(repair_pin)
                existing = by_pin.get(repair_pin)
                if employee is None or not employee.emp_active or existing is None:
                    raise RuntimeError("El PIN debe existir y estar activo en SQL y en el reloj.")
                code = str(employee.emp_code or "").strip()
                if (len(code) != 4 or not code.isascii() or not code.isdigit()
                        or int(code) == int(repair_pin)):
                    raise RuntimeError("El empleado necesita un emp_code de cuatro dígitos distinto de su PIN.")
                if str(existing.password or "").strip():
                    print("El usuario ya tiene contraseña en el reloj. Se conservó.")
                elif int(existing.privilege) != 0:
                    raise RuntimeError("La reparación solo admite usuarios normales del reloj.")
                else:
                    device.set_user(uid=existing.uid, user_id=str(existing.user_id), name=existing.name,
                                    privilege=existing.privilege, password=code,
                                    group_id=str(existing.group_id or ""), card=existing.card)
                    refreshed = next((u for u in device.get_users() if u.uid == existing.uid), None)
                    if refreshed is None or str(refreshed.password or "").strip() != code:
                        raise RuntimeError("No se pudo verificar la contraseña del usuario en el reloj.")
                    repaired_users = 1

            pushed_users = 0
            occupied_uids = [int(getattr(u, "uid", 0) or 0) for u in terminal_users]
            next_uid = max(occupied_uids, default=0) + 1
            for employee in employees:
                pin = str(employee.emp_pin).strip()
                if not pin.isdigit() or int(employee.emp_active) != 1 or pin in by_pin:
                    continue
                name = (str(employee.emp_firstname or "") + " " + str(employee.emp_lastname or "")).strip()[:24]
                code = str(employee.emp_code or "").strip()
                password = code if len(code) == 4 and code.isascii() and code.isdigit() and int(code) != int(pin) else ""
                device.set_user(uid=next_uid, user_id=pin, name=name, privilege=0,
                                password=password, group_id="", card=0)
                next_uid += 1
                pushed_users += 1

            # Volvemos a leer para incluir también a los usuarios recién
            # registrados desde el reloj antes de importar sus checadas.
            cursor.execute("SELECT id, emp_pin FROM dbo.hr_employee")
            emp_id_by_pin = {str(pin).strip(): emp_id for emp_id, pin in cursor.fetchall()}
            cursor.execute("SELECT TOP (1) id FROM dbo.att_terminal WHERE terminal_tcpip = ?", device_ip)
            terminal_row = cursor.fetchone()
            terminal_id = terminal_row[0] if terminal_row else None
            is_punch_identity, next_punch_id = allocate_id(cursor, "dbo.att_punches")
            known_marks = Counter()
            if attendance:
                stamps = [mark.timestamp for mark in attendance]
                cursor.execute(
                    """SELECT emp_id, punch_time, workcode, workstate, terminal_id, punch_type
                       FROM dbo.att_punches WHERE punch_time >= ? AND punch_time <= ?""",
                    min(stamps), max(stamps),
                )
                for employee_id, stamp, code, state, terminal, punch in cursor:
                    known_marks[(employee_id, stamp, str(code or "").strip(),
                                 str(state if state is not None else "").strip(), terminal,
                                 str(punch if punch is not None else "").strip())] += 1
            imported_marks = skipped_marks = unmatched_marks = 0

            for mark in sorted(attendance, key=lambda item: item.timestamp):
                emp_id = emp_id_by_pin.get(str(mark.user_id).strip())
                if emp_id is None:
                    unmatched_marks += 1
                    continue
                fields = ["emp_id", "punch_time", "workcode", "workstate", "terminal_id", "punch_type"]
                values = [emp_id, mark.timestamp, str(getattr(mark, "workcode", "") or ""),
                          str(getattr(mark, "status", "") or ""), terminal_id,
                          str(getattr(mark, "punch", "") or "")]
                key = tuple(values)
                if known_marks[key]:
                    known_marks[key] -= 1
                    skipped_marks += 1
                    continue
                if not is_punch_identity:
                    fields.insert(0, "id")
                    values.insert(0, next_punch_id)
                    next_punch_id += 1
                cursor.execute(
                    f"INSERT INTO dbo.att_punches ({', '.join('[' + f + ']' for f in fields)}) "
                    f"VALUES ({', '.join('?' for _ in fields)})", values,
                )
                imported_marks += 1

            result_text = (
            f"OK: usuarios reloj→SQL {imported_users}; usuarios SQL→reloj {pushed_users}; contraseñas reparadas {repaired_users}; "
            f"fecha local {sync_day.isoformat()}; checadas disponibles en reloj {len(attendance)}; "
            f"checadas nuevas en SQL {imported_marks}; ya existentes {skipped_marks}; "
            f"sin empleado asociado {unmatched_marks}; {clock_status}."
            )
            audit(cursor, "SYNC_OK", result_text, actor_id)
            cursor.execute("UPDATE dbo.rh_sync_config SET last_run_at=SYSUTCDATETIME(), next_run_at=CASE WHEN auto_enabled=1 THEN DATEADD(minute, interval_minutes, SYSUTCDATETIME()) ELSE NULL END WHERE id=1")
            connection.commit()
        print(result_text)
        return 0
    except Exception as exc:
        print(f"Error de sincronización: {exc}", file=sys.stderr)
        try:
            with sql_connection() as connection:
                cursor = connection.cursor()
                audit(cursor, "SYNC_ERROR", str(exc), actor_id)
                cursor.execute("UPDATE dbo.rh_sync_config SET last_run_at=SYSUTCDATETIME(), next_run_at=CASE WHEN auto_enabled=1 THEN DATEADD(minute, interval_minutes, SYSUTCDATETIME()) ELSE NULL END WHERE id=1")
                connection.commit()
        except Exception:
            pass
        return 1
    finally:
        if device is not None:
            try:
                device.disconnect()
            except Exception:
                pass
        if lock_connection is not None:
            try:
                lock_connection.close()
            except Exception:
                pass


if __name__ == "__main__":
    parser = argparse.ArgumentParser()
    parser.add_argument("--actor-id", type=int, default=None)
    parser.add_argument("--scheduled", action="store_true")
    parser.add_argument("--reparar-password-pin", metavar="PIN")
    args = parser.parse_args()
    if args.reparar_password_pin is not None and (not args.reparar_password_pin.isascii() or not args.reparar_password_pin.isdigit() or args.scheduled):
        parser.error("Indica un PIN numérico y ejecuta la reparación de forma manual.")
    raise SystemExit(main(args.actor_id, args.scheduled, args.reparar_password_pin))
