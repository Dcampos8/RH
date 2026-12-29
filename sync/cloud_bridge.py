"""Puente saliente HTTPS. Reutiliza el entorno y la conexión del sincronizador F19."""
import json
import hmac
import os
import re
import sys
import urllib.request
from datetime import datetime
from urllib.parse import urlsplit


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None


def post(action, **data):
    url = os.environ['RH_CLOUD_URL']
    secret = os.environ['RH_CLOUD_SECRET']
    if urlsplit(url).scheme != 'https' or len(secret) < 32:
        raise ValueError('Revisa URL HTTPS y secreto')
    request = urllib.request.Request(url, json.dumps(dict(action=action, **data)).encode(),
        {'Content-Type': 'application/json', 'X-RH-Key': secret})
    with urllib.request.build_opener(NoRedirect).open(request, timeout=30) as response:
        result = json.loads(response.read())
    if result.get('ok') is not True:
        raise RuntimeError('Respuesta de puente inválida')
    return result


def records(cursor, sql):
    cursor.execute(sql)
    names = [d[0] for d in cursor.description]
    return [dict(zip(names, row)) for row in cursor.fetchall()]


def mobile_accounts(rows, secret):
    result = []
    for row in rows:
        pin = str(row['pin']).strip()
        code = str(row['emp_code'] if row['emp_code'] is not None else '').strip()
        if not pin or not code or pin == code:
            continue
        message = f"rh-mobile:v1:{row['emp']}:{code}".encode('utf-8')
        result.append(dict(emp=row['emp'], site=row['site'], pin=pin,
                           emp_firstname=row['emp_firstname'][:100],
                           emp_lastname=(row.get('emp_lastname') or '').strip()[:255],
                           clave='ec1:' + hmac.digest(secret.encode('utf-8'), message, 'sha256').hex()))
    return result


def catalog(cursor):
    sites = records(cursor, """SELECT id,nombre,lat,lon,radio,gps,qr,tablet,
        CONVERT(varchar(40),pair_until,126) AS revision,
        CASE WHEN pair_until>SYSUTCDATETIME() THEN pairing END AS pairing,
        CONVERT(varchar(19),pair_until,120) AS pair_until FROM dbo.rh_site ORDER BY id""")
    accounts = records(cursor, """SELECT m.emp,m.site,e.emp_code,e.emp_pin AS pin,e.emp_firstname,e.emp_lastname
        FROM dbo.rh_mobile m JOIN dbo.hr_employee e ON e.id=m.emp
        WHERE e.emp_active=1 ORDER BY m.emp""")
    return {'sites': sites, 'accounts': mobile_accounts(accounts,os.environ['RH_CLOUD_SECRET'])}


class ImportCursor:
    """Solo registra la operación, nunca sus parámetros."""
    def __init__(self, cursor):
        self.cursor = cursor
        self.stage = 'validacion'

    def execute(self, sql, *args):
        table = re.search(r'dbo\.\w+', sql)
        self.stage = ('INSERT' if sql.startswith('DECLARE @new') else sql.split()[0]) + ' ' + (table.group() if table else 'metadatos')
        return self.cursor.execute(sql, *args)

    def fetchone(self):
        return self.cursor.fetchone()


def diagnostic(exc, stage):
    state = str(exc.args[0]) if exc.args else ''
    if not re.fullmatch('[A-Z0-9]{5}', state):
        state = '-'
    codes = re.findall(r'\((-?\d{1,8})\)(?=\s|$)', str(exc))
    hints = {'208':'tabla inexistente', '207':'columna inexistente',
             '229':'permiso insuficiente', '334':'trigger incompatible con OUTPUT',
             '515':'falta un campo obligatorio', '547':'restriccion de integridad',
             '2627':'clave duplicada', '2601':'indice unico', '8152':'dato demasiado largo',
             '2628':'dato demasiado largo', '245':'conversion de tipo'}
    code = next((c for c in codes if c in hints), codes[0] if codes else '-')
    return f'{type(exc).__name__} | {stage} | SQLSTATE {state} | SQL {code} {hints.get(code,"")}'


def store(cursor, row, allocate_id):
    uid = row['uuid']
    if not re.fullmatch('[a-f0-9]{32}', uid):
        raise ValueError('Identificador inválido')
    cursor.execute('SELECT punch FROM dbo.rh_cloud_receipt WITH (UPDLOCK,HOLDLOCK) WHERE uuid=?', uid)
    if cursor.fetchone():
        return
    if row['modo'] not in ('gps','tablet','qr') or row['movimiento'] not in range(4):
        raise ValueError('Movimiento inválido')
    cursor.execute('SELECT id FROM dbo.hr_employee WHERE id=? AND emp_pin=?',row['emp'],row['pin'])
    if not cursor.fetchone():
        raise ValueError('Empleado desconocido')
    stamp = datetime.strptime(row['punch_time'], '%Y-%m-%d %H:%M:%S')
    identity, next_id = allocate_id(cursor, 'dbo.att_punches')
    columns = ['emp_id','punch_time','punch_type','workstate']
    params = [row['emp'],stamp,str(row['movimiento']),'0']
    if not identity:
        columns.insert(0,'id')
        params.insert(0,next_id)
    # OUTPUT directo falla cuando la tabla del reloj tiene triggers habilitados.
    cursor.execute(f"""DECLARE @new TABLE (punch bigint);
        INSERT dbo.att_punches ({','.join(columns)})
        OUTPUT inserted.id INTO @new(punch) VALUES ({','.join('?' for _ in params)});
        SELECT punch FROM @new;""",params)
    punch = cursor.fetchone()[0]
    cursor.execute("""INSERT dbo.rh_evidence(punch,site,modo,movimiento,lat,lon,foto,distance_m,radius_m,accuracy_m)
        VALUES(?,?,?,?,?,?,?,?,?,?)""",punch,row['site'],row['modo'],row['movimiento'],
        row['lat'],row['lon'],row['foto'],row.get('distance_m'),row.get('radius_m'),row.get('accuracy_m'))
    cursor.execute('INSERT dbo.rh_cloud_receipt(uuid,punch) VALUES(?,?)',uid,punch)


def sync_reviews(conn, cursor, request, accounts):
    cursor.execute("SELECT OBJECT_ID('dbo.rh_mobile_request','U')")
    if not cursor.fetchone()[0]:
        return
    conn.commit()
    incoming = request('requests')['rows']
    accepted = []
    for row in incoming:
        uid = row['uuid']
        cursor.execute("""IF NOT EXISTS (SELECT 1 FROM dbo.rh_mobile_request WITH (UPDLOCK,HOLDLOCK) WHERE uuid=?)
            INSERT dbo.rh_mobile_request(uuid,emp,work_day,reason,created_utc,cloud)
            SELECT ?,id,CAST(? AS date),?,CONVERT(datetime2,?,120),1 FROM dbo.hr_employee
            WHERE id=? AND emp_pin=?""",uid,uid,row['work_day'],row['reason'],row['created_utc'],row['emp'],row['employee_number'])
        cursor.execute('SELECT uuid FROM dbo.rh_mobile_request WHERE uuid=? AND emp=? AND cloud=1',uid,row['emp'])
        if cursor.fetchone():
            accepted.append(uid)
    conn.commit()
    answers = records(cursor, """SELECT uuid,emp,answer,CONVERT(varchar(19),answered_utc,120) AS answered_utc
        FROM dbo.rh_mobile_request WHERE cloud=1 AND delivered=0 AND answered_utc IS NOT NULL""")
    history = {a['emp']:dict(emp=a['emp'],number=a['pin'],entries=[]) for a in accounts}
    for mark in records(cursor, """SELECT p.emp_id AS emp,p.id AS folio,CONVERT(varchar(19),p.punch_time,120) AS punch_time,
            r.movimiento,r.modo,c.uuid FROM dbo.att_punches p
            JOIN dbo.rh_mobile m ON m.emp=p.emp_id
            LEFT JOIN dbo.rh_evidence r ON r.punch=p.id
            LEFT JOIN dbo.rh_cloud_receipt c ON c.punch=p.id
            WHERE p.punch_time>=DATEADD(day,-29,CAST(GETDATE() AS date))"""):
        emp = mark['emp']
        if emp in history:
            history[emp]['entries'].append({k:v for k,v in mark.items() if k != 'emp'})
    conn.commit()
    delivered = request('reviews',ids=accepted,answers=answers,history=list(history.values()))['rows']
    for uid in delivered:
        cursor.execute('UPDATE dbo.rh_mobile_request SET delivered=1 WHERE uuid=? AND cloud=1 AND answered_utc IS NOT NULL',uid)
    conn.commit()
    if len(accepted) != len(incoming) or len(delivered) != len(answers):
        raise ValueError('Aclaraciones pendientes de validar')


def sync(conn, allocate_id, request=post):
    cursor = conn.cursor()
    cursor.execute("""SET NOCOUNT ON; SET XACT_ABORT ON;
        DECLARE @rc int;
        EXEC @rc=sys.sp_getapplock @Resource='RHCloud', @LockMode='Exclusive',
             @LockOwner='Session', @LockTimeout=0;
        SELECT @rc""")
    if cursor.fetchone()[0] < 0:
        return 0
    try:
        data = catalog(cursor)
        conn.commit()
        request('catalog',data=data)
        failed = set()
        total = 0
        for _ in range(20):
            batch = request('pull')
            pending = batch['pending']
            accepted = []
            for row in batch['rows']:
                tracked = ImportCursor(cursor)
                try:
                    store(tracked,row,allocate_id)
                    tracked.stage = 'COMMIT'
                    conn.commit()
                except Exception as exc:
                    conn.rollback()
                    failed.add(row['uuid'])
                    print('Pendiente',row['uuid'],diagnostic(exc,tracked.stage),file=sys.stderr)
                    continue
                accepted.append(row['uuid'])
            if accepted:
                pending = request('ack',ids=accepted)['pending']
                total += len(accepted)
            if pending <= len(failed) or not batch['rows']:
                break
        cursor.execute("""MERGE dbo.rh_cloud_status AS s USING (SELECT 1 AS id) x ON s.id=x.id
            WHEN MATCHED THEN UPDATE SET checked_at=SYSUTCDATETIME(),pending=?,rejected=?
            WHEN NOT MATCHED THEN INSERT(id,checked_at,pending,rejected) VALUES(1,SYSUTCDATETIME(),?,?);""",
            pending,len(failed),pending,len(failed))
        conn.commit()
        print('Confirmadas:',total,'Pendientes:',pending,'Errores:',len(failed))
        if 'accounts' in data:
            try:
                sync_reviews(conn,cursor,request,data['accounts'])
            except Exception as exc:
                conn.rollback()
                print('Aclaraciones pendientes:',type(exc).__name__,file=sys.stderr)
                return 1
        return 1 if failed else 0
    finally:
        conn.rollback()
        cursor.execute("EXEC sys.sp_releaseapplock @Resource='RHCloud', @LockOwner='Session'")
        conn.commit()


if __name__ == '__main__':
    from sync_device import sql_connection, allocate_id
    connection = sql_connection()
    try:
        sys.exit(sync(connection,allocate_id))
    finally:
        connection.close()
