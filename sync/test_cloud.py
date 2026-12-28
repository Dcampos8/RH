import unittest
from unittest.mock import Mock, patch
from cloud_bridge import sync, store, diagnostic, ImportCursor

ROW = dict(uuid='1'*32,emp=3,pin='003',site=4,punch_time='2026-06-01 03:47:11',
           movimiento=0,modo='qr',lat=None,lon=None,foto=None)


class BridgeTest(unittest.TestCase):
    def test_diagnostic(self):
        cursor = ImportCursor(Mock())
        cursor.execute('INSERT dbo.rh_evidence(punch) VALUES(?)', 10)
        message = diagnostic(Exception('42000','dato privado (229) (SQLExecDirectW)'),cursor.stage)
        self.assertIn('INSERT dbo.rh_evidence',message)
        self.assertIn('229',message)
        self.assertNotIn('privado',message)

    def test_retry(self):
        cursor = Mock()
        cursor.fetchone.side_effect = [None,(3,),(77,),(77,)]
        store(cursor,ROW,lambda *_: (True,None))
        store(cursor,ROW,lambda *_: (True,None))
        inserts=[c.args for c in cursor.execute.call_args_list if 'INSERT dbo.att_punches' in c.args[0]]
        self.assertEqual(len(inserts),1)
        self.assertIn('OUTPUT inserted.id INTO @new',inserts[0][0])
        self.assertEqual(str(inserts[0][1][1]),ROW['punch_time'])

    @patch('cloud_bridge.catalog',return_value={})
    @patch('cloud_bridge.store')
    def test_commit_before_ack(self,save,catalog):
        conn=Mock()
        conn.cursor.return_value.fetchone.return_value=(0,)
        events=[]
        conn.commit.side_effect=lambda:events.append('commit')
        save.side_effect=lambda *_:events.append('insert')
        def request(action,**kwargs):
            events.append(action)
            if action=='pull':return dict(rows=[ROW],pending=1)
            if action=='ack':raise TimeoutError()
        with self.assertRaises(TimeoutError):sync(conn,None,request)
        index=events.index('ack')
        self.assertEqual(events[index-2:index],['insert','commit'])

    @patch('cloud_bridge.catalog',return_value={})
    @patch('cloud_bridge.store',side_effect=ValueError)
    def test_failure_no_ack(self,save,catalog):
        conn=Mock()
        conn.cursor.return_value.fetchone.return_value=(0,)
        request=Mock(side_effect=[{},dict(rows=[ROW],pending=1)])
        self.assertEqual(sync(conn,None,request),1)
        self.assertEqual(request.call_count,2)
        self.assertTrue(conn.rollback.called)


if __name__=='__main__':
    unittest.main()
