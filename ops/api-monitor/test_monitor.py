#!/usr/bin/env python3
"""Synthetic only; no server or private records needed for unit tests."""
import base64, datetime as dt, hashlib, hmac, importlib.machinery, json, os, tempfile, time, unittest
from pathlib import Path
from common import event, route_of, percentiles, BINS, ClickHouse
from collector import Spool, EDGE, validate_frame
from reader import normalized, Analytics, Cache, fill, table_ids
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
    def test_provider_callbacks_are_named_and_carry_no_message_data(self):
        for route in ('/mo','/delivery','/payments/zarinpal/callback','/payments/sep/callback','/telegram/webhook','/health','/web/other'):
            self.assertEqual(route_of(route),route)
            self.assertEqual(normalized({'route':route})['route'],route)
        raw=make_record();raw.update(uri='/mo?from=09121234567&content=PRIVATE&token=SECRET',principal='forged')
        row=parse(json.dumps(raw).encode())
        self.assertEqual((row['route'],row['auth_kind']),('/mo','unknown'))
        for private in ('09121234567','PRIVATE','SECRET'):self.assertNotIn(private,json.dumps(row))
    def test_encrypted_user_identity_is_bound_and_expires(self):
        from cryptography.hazmat.primitives.ciphers.aead import AESGCM
        import os
        raw=make_record();rid=raw["request_id"];now=int(time.time())
        key=hmac.new(BRIDGE.encode(),b"ellsms-monitor-identity-v2",hashlib.sha256).digest()
        def encrypted(payload, request_id=rid):
            nonce=os.urandom(12)
            text=json.dumps(payload,separators=(",",":")).encode()
            cipher=AESGCM(key).encrypt(nonce,text,("ellsms.monitor.user.v2:"+request_id).encode())
            return "v2:"+request_id+":"+nonce.hex()+":"+cipher[:-16].hex()+":"+cipher[-16:].hex()
        payload={"u":987654321,"k":"legacy","o":0,"iat":now}
        one=encrypted(payload);two=encrypted(payload)
        self.assertNotEqual(one,two)
        self.assertNotIn("987654321",one)
        raw.update(uri="/sms/url_send.html?username=CLAIMED&password=SECRET",principal=one)
        result=parse(json.dumps(raw).encode())
        self.assertEqual((result["authenticated_user_id"],result["auth_kind"],result["api_key_id"],result["key_creator_user_id"]),(987654321,"legacy",0,0))
        self.assertNotIn(one,json.dumps(result));self.assertNotIn("CLAIMED",json.dumps(result))
        mobile={**raw,"uri":"/api/mobile/v1/me","principal":encrypted({**payload,"k":"mobile","o":55})}
        result=parse(json.dumps(mobile).encode())
        self.assertEqual((result["authenticated_user_id"],result["auth_kind"],result["organization_id"]),(987654321,"mobile",55))
        for bad in [
            {**raw,"principal":one[:-1]+("0" if one[-1]!="0" else "1")},
            {**raw,"request_id":"f"*32},
            {**raw,"uri":"/api/mobile/v1/me"},
            {**raw,"principal":encrypted({**payload,"iat":now-301})},
            {**raw,"principal":encrypted({**payload,"iat":now+30})},
            {**raw,"principal":encrypted({**payload,"o":5})},
            {**raw,"principal":encrypted({**payload,"u":True})},
            {**raw,"principal":"v2:"+rid+":"+("a"*1024)},
        ]:
            self.assertEqual(parse(json.dumps(bad).encode())["authenticated_user_id"],0)
        self.assertEqual(event("fixture","1"*32,item(json.dumps(raw).encode()),SALT,"c"*64,time.time())["authenticated_user_id"],0)
        old=parse(line());self.assertEqual((old["authenticated_user_id"],old["auth_kind"],old["api_key_id"],old["key_creator_user_id"]),(0,"api_key",2,3))
        self.assertEqual(normalized({"authenticated_user_id":"987654321"})["authenticated_user_id"],987654321)
        # Decimal string over JSON preserves all 64-bit actor identifiers in browsers.
        self.assertEqual(table_ids({"authenticated_user_id":9007199254740993})["authenticated_user_id"],"9007199254740993")
        with self.assertRaises(ValueError):normalized({"range":"30d","authenticated_user_id":"1"})
        with self.assertRaises(ValueError):normalized({"authenticated_user_id":"1 OR 1=1"})

    def test_schema_pending_does_not_interrupt_request_counts(self):
        from reader import Analytics
        class Old:
            def __init__(self):self.body=None
            def identity_schema(self):return False
            def run(self,query,params=None,data=None,timeout=None):
                if query.startswith("INSERT INTO api_monitor.events"):self.body=json.loads(data)
        with tempfile.TemporaryDirectory() as d:
            root=Path(d);f=root/"stage.log";f.write_bytes(line());frame=EDGE.pull(f,{"read_from":"backfill"})
            record=parse(line());record.update(authenticated_user_id=1234,auth_kind="legacy",api_key_id=0,key_creator_user_id=0,organization_id=0)
            sp=Spool(root/"spool.sqlite");sp.commit_pull(frame,[record],0);old=Old()
            self.assertEqual(sp.drain(old,"fixture"),1)
            self.assertEqual(sp.get("identity_unpersisted"),1)
            self.assertNotIn("authenticated_user_id",old.body);self.assertNotIn("auth_kind",old.body)
            self.assertEqual(Analytics(old,root/"status.json").snapshot(normalized({"authenticated_user_id":"1234"}))["state"],"identity_schema_pending")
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
            def identity_schema(self):return True
            def run(self,*a,**kw):raise RuntimeError('simulated unavailable')
        with tempfile.TemporaryDirectory() as d:
            f=Path(d)/'stage.log';f.write_bytes(line());frame=EDGE.pull(f,{'read_from':'backfill'})
            sp=Spool(Path(d)/'spool.sqlite');r=[parse(line())];sp.commit_pull(frame,r,0);sp.commit_pull(frame,r,0);self.assertEqual(sp.size()[0],1)
            with self.assertRaises(RuntimeError):sp.drain(Fail(),'fixture')
            self.assertEqual(sp.size()[0],1)
if __name__=='__main__':unittest.main()
