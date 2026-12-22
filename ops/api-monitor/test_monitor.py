#!/usr/bin/env python3
"""Synthetic only; no server or private records needed for unit tests."""
import base64, datetime as dt, hashlib, hmac, importlib.machinery, json, os, tempfile, time, unittest
from pathlib import Path
from common import event, route_of, percentiles, BINS, ClickHouse
from collector import Spool, EDGE, validate_frame
from reader import normalized, Analytics, Cache, fill
SALT='a'*64;BRIDGE='b'*64
def make_record(i=0, status=200):
    rid=f'{i:032x}';v=f'{rid}:1:2:3';sig=hmac.new(BRIDGE.encode(),v.encode(),hashlib.sha256).hexdigest()
    return {'time':dt.datetime.now(dt.timezone.utc).isoformat(),'ip':'192.0.2.7','method':'POST','uri':'/api/v1/messages?phone=PRIVATE','status':str(status),'request_time':'0.042','upstream_time':'0.010, 0.020','request_id':rid,'principal':v+':'+sig}
def line(i=0,status=200):return json.dumps(make_record(i,status)).encode()+b'\n'
def item(raw,offset=0):return {'line':base64.b64encode(raw).decode(),'offset':offset}
def parse(raw,offset=0):return event('fixture','1'*32,item(raw,offset),SALT,BRIDGE,time.time())
class TestMonitor(unittest.TestCase):
    def test_separate_production_edge_config(self):
        self.assertEqual(EDGE.helper_config([]),(EDGE.CONFIG,False))
        self.assertEqual(EDGE.helper_config(["--production"]),(EDGE.PRODUCTION_CONFIG,True))
        self.assertTrue(EDGE.allowed_log(EDGE.PRODUCTION_LOG,True))
        self.assertFalse(EDGE.allowed_log(Path("/var/log/nginx/ellsms-monitor/stage-access.log"),True))
        self.assertFalse(EDGE.allowed_log(EDGE.PRODUCTION_LOG,False))
        with self.assertRaises(ValueError):EDGE.helper_config(["/etc/passwd"])

    def test_sanitized(self):
        r=parse(line());self.assertEqual(r['route'],'/api/v1/messages');self.assertEqual(r['ip_mask'],'192.0.2.0/24');self.assertEqual(r['upstream_ms'],30);self.assertEqual(r['api_key_id'],2);self.assertNotIn('PRIVATE',json.dumps(r));self.assertNotIn('principal',r)
        raw=make_record();raw['request_id']='f'*32;self.assertEqual(parse(json.dumps(raw).encode())['api_key_id'],0)
        self.assertEqual(route_of('/api/v1/private/09121234567'),'/api/other')
    def test_legacy_and_mobile_routes_are_bounded(self):
        raw=make_record(status=429);raw.update(uri='/sms/url_send.html?username=PRIVATE&password=SECRET&destination=09121234567&content=PRIVATE',principal='')
        row=parse(json.dumps(raw).encode())
        self.assertEqual(row['route'],'/sms/url_send.html')
        self.assertEqual(row['status'],429)
        self.assertEqual(row['organization_id'],0)
        self.assertEqual(row['api_key_id'],0)
        self.assertNotIn('SECRET',json.dumps(row))
        self.assertNotIn('09121234567',json.dumps(row))
        self.assertEqual(route_of('/sms/unknown/09121234567?password=PRIVATE'),'/sms/other')
        self.assertEqual(route_of('/api/mobile/v1/messages/sent/private-ref/?token=PRIVATE'),'/api/mobile/v1/messages/sent/{ref}')
        self.assertEqual(route_of('/api/mobile/v1/contacts/1234/'),'/api/mobile/v1/contacts/{id}')
        self.assertEqual(route_of('/api/mobile/v1/unknown/private'),'/api/other')
        self.assertEqual(normalized({'route':'/sms/url_send.html'})['route'],'/sms/url_send.html')
        self.assertEqual(normalized({'route':'/sms/other'})['route'],'/sms/other')
        raw=make_record(status=200);raw.update(uri='/sms/url_send.html?password=PRIVATE',principal='forged')
        self.assertEqual(parse(json.dumps(raw).encode())['api_key_id'],0)
    def test_quantiles(self):
        hist=[0 if b<50 else 50 if b<500 else 95 if b<1000 else 100 for b in BINS]
        self.assertEqual(percentiles(hist,100),[50,500,1000])
    def test_cursor_rotation(self):
        with tempfile.TemporaryDirectory() as d:
            f=Path(d)/'stage.log';f.write_bytes(line(0))
            c=validate_frame(EDGE.pull(f,{'read_from':'end'}));self.assertEqual(c['items'],[])
            with f.open('ab') as out:out.write(line(1,429)+line(2)[:-1])
            r=validate_frame(EDGE.pull(f,{'cursor':c['cursor']}));self.assertEqual(len(r['items']),1)
            with f.open('ab') as out:out.write(b'\n')
            rr=validate_frame(EDGE.pull(f,{'cursor':r['cursor']}));self.assertEqual(len(rr['items']),1)
            f.rename(f.with_name('stage.log.1'));f.write_bytes(line(3,502))
            nxt=validate_frame(EDGE.pull(f,{'cursor':rr['cursor']}))
            if not nxt['items']:nxt=validate_frame(EDGE.pull(f,{'cursor':nxt['cursor']}))
            self.assertEqual(len(nxt['items']),1);self.assertIsNone(nxt['gap'])
            f.write_bytes(line(4,504));tr=validate_frame(EDGE.pull(f,{'cursor':nxt['cursor']}));self.assertEqual(tr['gap'],'copytruncate_or_overwrite')
    def test_restart_and_missing_rotation(self):
        with tempfile.TemporaryDirectory() as d:
            root=Path(d);f=root/'stage.log';f.write_bytes(line(0));initial=EDGE.pull(f,{'read_from':'end'})
            store=root/'spool.sqlite';sp=Spool(store);sp.commit_pull(initial,[],0);saved=sp.get('cursor');sp.db.close()
            # Any process restart resumes the committed cursor; unread rotation disappearing is explicit.
            f.rename(root/'stage.old');f.write_bytes(line(1,429));(root/'stage.old').unlink()
            restarted=Spool(store);a=validate_frame(EDGE.pull(f,{'cursor':restarted.get('cursor')}))
            self.assertEqual(saved,initial['cursor']);self.assertEqual(a['gap'],'rotation_gap')
            restarted.commit_pull(a,[event('fixture',a['stream'],x,SALT,BRIDGE,time.time()) for x in a['items']],0)
            self.assertEqual(restarted.get('gaps'),1);self.assertEqual(restarted.size()[0],1)
    def test_initial_and_bounds(self):
        with tempfile.TemporaryDirectory() as d:
            f=Path(d)/'stage.log';f.write_bytes(b'x'*9000+b'\n'+line())
            a=validate_frame(EDGE.pull(f,{'read_from':'backfill','max_lines':2}));self.assertEqual(a['dropped'],1);self.assertEqual(len(a['items']),1)
            with self.assertRaises(ValueError):EDGE.pull(f,{'read_from':'../../etc/passwd'})
    def test_filters(self):
        self.assertEqual(normalized({'ip':'2001:0db8::1'})['ip'],'2001:db8::1')
        with self.assertRaises(ValueError):normalized({'range':'30d','ip':'192.0.2.1'})
        with self.assertRaises(ValueError):normalized({'route':'a\';DROP TABLE events'})
    def test_idle_coverage(self):
        status={'coverage_start':'1970-01-01 00:00:10','covered_through':13}
        a=fill([],9,14,1,status);self.assertEqual([x['n'] for x in a],[None,0,0,0,None])
    def test_spool_replay(self):
        class Fail:
            def run(self,*a,**kw):raise RuntimeError('simulated unavailable')
        with tempfile.TemporaryDirectory() as d:
            f=Path(d)/'stage.log';f.write_bytes(line());frame=EDGE.pull(f,{'read_from':'backfill'})
            sp=Spool(Path(d)/'spool.sqlite');r=[parse(line())];sp.commit_pull(frame,r,0);sp.commit_pull(frame,r,0);self.assertEqual(sp.size()[0],1)
            with self.assertRaises(RuntimeError):sp.drain(Fail(),'fixture')
            self.assertEqual(sp.size()[0],1)
if __name__=='__main__':unittest.main()
