#!/usr/bin/env python3
"""Explicit synthetic sustained test. Requires a disposable ClickHouse schema and test credentials.
Never run against a production/staging database. Source is fixed fixture-load and rejects existing rows."""
import concurrent.futures, hashlib, hmac, json, os, tempfile, threading, time
from pathlib import Path
from common import ClickHouse, event
from collector import Spool, EDGE, emit_status, validate_frame
from reader import Analytics, normalized, fmt
from test_monitor import make_record, SALT, BRIDGE
SOURCE='fixture-load'
def main():
    url=os.environ['FIXTURE_CH_URL']
    if not url.startswith(('http://127.0.0.1:','http://localhost:')):raise SystemExit('local disposable ClickHouse required')
    writer=ClickHouse('monitor_writer',os.environ['FIXTURE_CH_PASSWORD'],url)
    reader=ClickHouse('monitor_reader',os.environ['FIXTURE_CH_PASSWORD'],url)
    assert int(reader.select("SELECT count() c FROM api_monitor.events FINAL WHERE source='fixture-load'")[0]['c'])==0
    seconds=int(os.environ.get('FIXTURE_SECONDS','60'));rps=int(os.environ.get('FIXTURE_RPS','1000'))
    assert 1<=seconds<=120 and 1<=rps<=1000
    encrypted=os.environ.get("FIXTURE_ENCRYPTED_ACTORS")=="1"
    if encrypted:
        from cryptography.hazmat.primitives.ciphers.aead import AESGCM
        cipher=AESGCM(hmac.new(BRIDGE.encode(),b"ellsms-monitor-identity-v2",hashlib.sha256).digest())
        assert writer.identity_schema() and reader.identity_schema()
    with tempfile.TemporaryDirectory() as d:
        p=Path(d);log=p/'stage.log';log.touch();sp=Spool(p/'spool.sqlite');status=p/'collector.json';done=threading.Event()
        begin=time.monotonic();start_wall=int(time.time())
        sp.commit_pull(EDGE.pull(log,{'read_from':'end'}),[],0)
        emit_status(sp,status,'healthy');a=Analytics(reader,status)
        capture=[];err=[];counts=[];timings=[]
        def produce():
            try:
                for t in range(seconds):
                    lines=[]
                    for i in range(rps):
                        x=make_record(t*rps+i,[200,200,200,429,499,502,504][(t*rps+i)%7])
                        x['ip']=f'192.0.2.{1+i%50}';x['request_time']=str(.01+(i%200)/1000);x['uri']=['/api/v1/messages','/api/v1/balance','/api/v1/contacts'][i%3]
                        if encrypted:
                            kind="legacy" if i%2==0 else "mobile"
                            x["uri"]="/sms/url_send.html" if kind=="legacy" else "/api/mobile/v1/me"
                            nonce=os.urandom(12);rid=x["request_id"]
                            payload=json.dumps({"u":100+i%30,"k":kind,"o":0 if kind=="legacy" else 55,"iat":int(time.time())}).encode()
                            value=cipher.encrypt(nonce,payload,("ellsms.monitor.user.v2:"+rid).encode())
                            x["principal"]="v2:"+rid+":"+nonce.hex()+":"+value[:-16].hex()+":"+value[-16:].hex()
                        lines.append(json.dumps(x,separators=(',',':'))+'\n')
                    with log.open('a') as f:f.writelines(lines)
                    time.sleep(max(0,begin+t+1-time.monotonic()))
            finally:done.set()
        def dashboards():
            with concurrent.futures.ThreadPoolExecutor(max_workers=10) as ex:
                while not done.is_set():
                    started=time.monotonic()
                    def run():
                        try:
                            result=a.snapshot(normalized({})); return result['state']=='ok' and result['top']['state']=='ok'
                        except Exception:return False
                    outcome=list(ex.map(lambda _:run(), range(10)))
                    capture.extend(outcome);timings.append(time.monotonic()-started)
                    time.sleep(max(0,2-(time.monotonic()-started)))
        th=threading.Thread(target=produce);dash=threading.Thread(target=dashboards);th.start();dash.start()
        gap=0;bad=0
        while not done.is_set() or not counts or counts[-1]<seconds*rps:
            frame=validate_frame(EDGE.pull(log,{'cursor':sp.get('cursor'),'max_lines':4000}))
            rec=[]
            for item in frame['items']:
                try:rec.append(event(SOURCE,frame['stream'],item,SALT,BRIDGE,time.time()))
                except Exception:bad+=1
            sp.commit_pull(frame,rec,0);gap+=int(bool(frame['gap']));sp.drain(writer,SOURCE)
            if not frame['more']:sp.put('covered_through',max(0,frame['pulled_at']-1))
            emit_status(sp,status,'catching_up' if frame['more'] else 'healthy')
            counts.append(sp.get('ingested',0))
            if time.monotonic()-begin>seconds+30:break
            time.sleep(.1 if frame['more'] else 1)
        th.join();dash.join()
        observed=int(reader.select("SELECT count() c FROM api_monitor.events FINAL WHERE source='fixture-load'")[0]['c'])
        result={'target':seconds*rps,'actual':observed,'duration_seconds':round(time.monotonic()-begin,3),'synthetic_rps_target':rps,'dashboard_requests':len(capture),'dashboard_successes':sum(capture),'max_dashboard_batch_seconds':round(max(timings,default=0),3),'gaps':gap,'parse_errors':bad,'spool_pending':sp.size()[0]}
        if encrypted:
            count=int(reader.select("SELECT count() c FROM api_monitor.events FINAL WHERE source='fixture-load' AND authenticated_user_id>0")[0]['c'])
            result["encrypted_actors_observed"]=count
            assert count==seconds*rps
        print(json.dumps(result,indent=2)); assert observed==seconds*rps and bad==0 and gap==0 and sp.size()[0]==0
if __name__=='__main__':main()
