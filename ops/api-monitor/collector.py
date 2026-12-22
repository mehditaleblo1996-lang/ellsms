#!/usr/bin/env python3
"""SSH ingestion, durable bounded sanitized SQLite spool and exact-replay ClickHouse rollups."""
import argparse, calendar, base64, fcntl, ipaddress, json, os, re, shlex, sqlite3, subprocess, sys, time
from pathlib import Path
from common import ClickHouse, SOURCE_RE, event, minute_of, secret
from importlib.machinery import SourceFileLoader
EDGE=SourceFileLoader("edge_pull",str(Path(__file__).with_name("edge-pull.py"))).load_module()

BATCH=4000
MAX_WIRE=4*1024*1024
MAX_PENDING=300000
MAX_SPOOL_BYTES=384*1024*1024
PULL_SECONDS=2
ROLLUP=Path(__file__).with_name("rollup.sql").read_text()
SCHEMA="""
CREATE TABLE IF NOT EXISTS spool(id TEXT PRIMARY KEY, ts TEXT NOT NULL, body TEXT NOT NULL) WITHOUT ROWID;
CREATE INDEX IF NOT EXISTS spool_ts ON spool(ts);
CREATE TABLE IF NOT EXISTS metadata(k TEXT PRIMARY KEY,v TEXT NOT NULL) WITHOUT ROWID;
"""
class Spool:
    def __init__(self,path):
        self.db=sqlite3.connect(path,timeout=10,isolation_level=None)
        self.db.execute("PRAGMA journal_mode=WAL")
        self.db.execute("PRAGMA synchronous=FULL")
        self.db.execute("PRAGMA busy_timeout=10000")
        self.db.execute("PRAGMA wal_autocheckpoint=512")
        self.db.execute("PRAGMA max_page_count=131072")
        self.db.executescript(SCHEMA)
    def get(self,k,default=None):
        r=self.db.execute("SELECT v FROM metadata WHERE k=?",(k,)).fetchone()
        return json.loads(r[0]) if r else default
    def put(self,k,v):
        self.db.execute("INSERT INTO metadata VALUES (?,?) ON CONFLICT(k) DO UPDATE SET v=excluded.v",(k,json.dumps(v,separators=(",",":"))))
    def size(self):
        return self.db.execute("SELECT count(*),coalesce(sum(length(body)),0),min(ts) FROM spool").fetchone()
    def commit_pull(self,frame,records,errors):
        self.db.execute("BEGIN IMMEDIATE")
        try:
            self.db.executemany("INSERT OR IGNORE INTO spool VALUES(?,?,?)",[(r["event_id"],r["ts"],json.dumps(r,separators=(",",":"),ensure_ascii=True)) for r in records])
            self.put("cursor",frame["cursor"])
            if self.get("coverage_start") is None:
                self.put("coverage_start", min((r["ts"] for r in records), default=time.strftime("%Y-%m-%d %H:%M:%S",time.gmtime())))
            if frame["gap"] or errors or frame["dropped"]:
                # Existing rows remain observable, but empty historical buckets before this
                # conservative reset cannot honestly be displayed as zero.
                self.put("coverage_start",time.strftime("%Y-%m-%d %H:%M:%S",time.gmtime()))
            self.put("parse_errors",self.get("parse_errors",0)+errors)
            self.put("dropped",self.get("dropped",0)+frame["dropped"])
            self.put("gaps",self.get("gaps",0)+int(bool(frame["gap"])))
            if frame["gap"]:self.put("last_gap",frame["gap"])
            self.put("last_success",int(time.time()));self.put("remote_more",bool(frame["more"]))
            self.put("remote_observed",min(int(time.time()),frame["pulled_at"]))
            self.put("initial_skipped",self.get("initial_skipped",0)+frame.get("initial_skipped",0))
            if records:self.put("last_event",max(self.get("last_event",""),max(r["ts"] for r in records)))
            self.db.commit()
        except BaseException:self.db.rollback();raise
    def version(self):
        v=max(time.time_ns(),self.get("rollup_version",0)+1);self.put("rollup_version",v);return v
    def drain(self,ch,source):
        rows=self.db.execute("SELECT id,ts,body FROM spool ORDER BY ts,id LIMIT ?",(BATCH,)).fetchall()
        if not rows:return 0
        # Ignore already-retained data after an outage >7 days; count loss explicitly.
        cutoff=time.strftime("%Y-%m-%d %H:%M:%S",time.gmtime(time.time()-7*86400))
        valid=[r for r in rows if r[1]>=cutoff]
        identity_unpersisted=0
        if valid:
            # Retry safe even after network loss following a successful insert. Raw reads and
            # rollups always use FINAL over deterministic event IDs.
            identity_ready=ch.identity_schema()
            columns="source,event_id,ts,route,method,status,total_ms,upstream_ms,ip,ip_mask,ip_hash,organization_id,api_key_id,key_creator_user_id"
            if identity_ready:columns+=",authenticated_user_id,auth_kind"
            payload=[]
            for row in valid:
                body=json.loads(row[2])
                if identity_ready:
                    body.setdefault("authenticated_user_id",0)
                    body.setdefault("auth_kind","api_key" if body.get("api_key_id") else "unknown")
                else:
                    identity_unpersisted+=int(bool(body.pop("authenticated_user_id",0)))
                    body.pop("auth_kind",None)
                payload.append(json.dumps(body,separators=(",",":")))
            ch.run(f"INSERT INTO api_monitor.events ({columns}) FORMAT JSONEachRow",data=("\n".join(payload)+"\n").encode(),timeout=20)

            # Absolute per-minute rolls, not additive MV. Group contiguous minutes into bounded
            # ranges. A crash between raw insert and rollup/dequeue replays the same batch.
            minutes=sorted({minute_of(r[1]) for r in valid})
            # Batch can include old timestamps; recompute touched minutes only. Max 4000
            # minute groups in pathological inputs; normal high-RPS batches touch 1 to 3.
            for i in range(0,len(minutes),16):
                chunk=minutes[i:i+16]
                version=self.version()
                # Exact minute inclusion via a parameterized Array(DateTime) is unnecessary:
                # a range across sparse minutes can be expensive. Merge contiguous minute runs.
                runs=[]
                for m in chunk:
                    mt=calendar.timegm(time.strptime(m,"%Y-%m-%d %H:%M:%S"))
                    if runs and mt-runs[-1][2]==60:runs[-1]=(runs[-1][0],m,mt)
                    else:runs.append((m,m,mt))
                for start,end,_ in runs:
                    ch.run(ROLLUP,{"source":source,"version":version,"start":start,"end":end},timeout=25)
        self.db.execute("BEGIN IMMEDIATE")
        try:
            self.db.executemany("DELETE FROM spool WHERE id=?",[(r[0],) for r in rows])
            self.put("expired",self.get("expired",0)+len(rows)-len(valid))
            self.put("ingested",self.get("ingested",0)+len(valid))
            self.put("identity_unpersisted",self.get("identity_unpersisted",0)+identity_unpersisted)
            self.put("last_drain",int(time.time()))
            self.db.commit()
        except BaseException:self.db.rollback();raise
        return len(rows)

def secure_ssh(host,port,key,known_hosts,req,user="ellsmsmon"):
    if user not in ("ellsmsmon","ellsmsmon-prod"):raise ValueError("invalid collector SSH user")
    # IP only: no user-controlled options, shell command, or arbitrary hostname/DNS redirect.
    host=str(ipaddress.ip_address(host))
    args=["ssh","-T","-F","/dev/null","-o","BatchMode=yes","-o","StrictHostKeyChecking=yes",
          "-o","IdentitiesOnly=yes","-o","ForwardAgent=no","-o","ClearAllForwardings=yes","-o","ConnectTimeout=5",
          "-o","ServerAliveInterval=3","-o","ServerAliveCountMax=2","-o","LogLevel=ERROR",
          "-o",f"UserKnownHostsFile={known_hosts}","-o","GlobalKnownHostsFile=/dev/null","-i",key,"-p",str(port),
          "-l",user,"--",host,"pull-v1"]
    # Pinned host + forced helper limits response. No remote output or credentials propagated to logs.
    import select
    with subprocess.Popen(args,stdin=subprocess.PIPE,stdout=subprocess.PIPE,stderr=subprocess.DEVNULL) as proc:
        try:
            proc.stdin.write((json.dumps(req,separators=(",",":"))+"\n").encode());proc.stdin.close()
            deadline=time.monotonic()+15;out=bytearray()
            while True:
                left=deadline-time.monotonic()
                if left<=0 or not select.select([proc.stdout],[],[],left)[0]:raise RuntimeError("SSH pull timeout")
                block=os.read(proc.stdout.fileno(),min(65536,MAX_WIRE+1-len(out)))
                if not block:break
                out.extend(block)
                if len(out)>MAX_WIRE:raise RuntimeError("SSH frame too large")
            if proc.wait(timeout=max(.1,deadline-time.monotonic())):raise RuntimeError("SSH pull unavailable")
            return json.loads(out)
        finally:
            if proc.poll() is None:proc.kill()

def validate_frame(frame):
    if not isinstance(frame,dict) or frame.get("version")!=1 or not isinstance(frame.get("items"),list) or len(frame["items"])>BATCH or not ID_RE.fullmatch(frame.get("stream","")):raise ValueError("bad frame")
    edge=EDGE
    if not edge.valid_cursor(frame.get("cursor")) or type(frame.get("more")) is not bool or not type(frame.get("dropped")) is int or not 0<=frame["dropped"]<=BATCH or frame.get("gap") not in (None,"rotation_gap","copytruncate_or_overwrite","partial_rotated_record"):raise ValueError("bad cursor")
    if type(frame.get("initial_skipped")) is not int or frame["initial_skipped"]<0:raise ValueError("bad initial skip")
    if type(frame.get("pulled_at")) is not int or not abs(int(time.time())-frame["pulled_at"])<=60:raise ValueError("edge clock skew")
    return frame
from common import ID_RE
def emit_status(spool,path,state):
    count,size,oldest=spool.size();now=int(time.time())
    last=spool.get("last_success",0);remote_more=spool.get("remote_more",False)
    lag=None
    oldest_event=oldest or (spool.get("last_event") if remote_more else None)
    if oldest_event:
        import datetime as dt
        lag=max(0,now-int(dt.datetime.fromisoformat(oldest_event).replace(tzinfo=dt.timezone.utc).timestamp()))
    elif last and state=="healthy":lag=0
    info={"state":state,"updated_at":now,"last_success":last,"last_drain":spool.get("last_drain",0),"last_event":spool.get("last_event"),
          "pending":count,"spool_bytes":size,"lag_seconds":lag,"remote_more":remote_more,"gaps":spool.get("gaps",0),"last_gap":spool.get("last_gap"),
          "dropped":spool.get("dropped",0),"parse_errors":spool.get("parse_errors",0),"expired":spool.get("expired",0),"ingested":spool.get("ingested",0),"identity_unpersisted":spool.get("identity_unpersisted",0),"initial_skipped":spool.get("initial_skipped",0),"coverage_start":spool.get("coverage_start"),"covered_through":spool.get("covered_through",0)}
    tmp=path.with_suffix(".tmp");tmp.write_text(json.dumps(info,separators=(",",":")));os.chmod(tmp,0o644);os.replace(tmp,path)

def main():
    p=argparse.ArgumentParser();p.add_argument("--once",action="store_true");p.add_argument("--local-file",type=Path,help="local synthetic test fixture only, no production path");p.add_argument("--state-dir",type=Path,default=Path("/state"));p.add_argument("--status-dir",type=Path,default=Path("/status"));args=p.parse_args()
    environment=os.environ.get("API_MONITOR_ENVIRONMENT","staging")
    if environment not in ("staging","production"):raise SystemExit("invalid monitor environment")
    user="ellsmsmon-prod" if environment=="production" else "ellsmsmon"
    source=os.environ.get("API_MONITOR_SOURCE") or environment+"-edge"
    if environment=="production" and not source.startswith("production-"):raise SystemExit("production requires a production source identifier")
    if not SOURCE_RE.fullmatch(source):raise SystemExit("invalid source identifier")
    host=os.environ.get("API_MONITOR_EDGE_IP","");port=int(os.environ.get("API_MONITOR_EDGE_PORT","22"))
    if not args.local_file:ipaddress.ip_address(host)
    if not 1<=port<=65535:raise SystemExit("invalid SSH port")
    mode=os.environ.get("API_MONITOR_READ_FROM","end")
    if mode not in ("end","backfill"):raise SystemExit("invalid read_from")
    salt=secret(os.environ.get("API_MONITOR_IP_SALT_FILE","/secrets/ip-salt"))
    bridge=secret(os.environ.get("API_MONITOR_BRIDGE_TOKEN_FILE","/secrets/bridge-token"))
    ch=ClickHouse("monitor_writer",secret(os.environ.get("API_MONITOR_WRITER_PASSWORD_FILE","/secrets/ch-password")),os.environ.get("API_MONITOR_CH_URL"))
    args.state_dir.mkdir(mode=0o700,parents=True,exist_ok=True);args.status_dir.mkdir(mode=0o755,parents=True,exist_ok=True)
    lock=open(args.state_dir/"collector.lock","a")
    try:fcntl.flock(lock,fcntl.LOCK_EX|fcntl.LOCK_NB)
    except BlockingIOError:raise SystemExit("collector already running")
    spool=Spool(args.state_dir/"spool.sqlite");status=args.status_dir/"collector.json"
    if spool.get("source") not in (None,source):raise SystemExit("source cannot change for an existing spool")
    spool.put("source",source)
    if args.local_file:
        edge=EDGE
    backoff=2
    while True:
        state="healthy"
        try:
            # Drain first; on CH outage we continue pulling only up to the durable bounded spool.
            try:spool.drain(ch,source)
            except RuntimeError:state="draining"
            count,size,_=spool.size()
            if count>=MAX_PENDING or size>=MAX_SPOOL_BYTES:
                state="backpressure"
            else:
                req={"cursor":spool.get("cursor"),"read_from":mode,"max_lines":min(BATCH,MAX_PENDING-count),"backfill_bytes":16*1024*1024}
                frame=validate_frame(edge.pull(args.local_file,req) if args.local_file else secure_ssh(host,port,"/secrets/id_ed25519","/secrets/known_hosts",req,user=user))
                records=[];bad=0;now=time.time()
                for item in frame["items"]:
                    try:records.append(event(source,frame["stream"],item,salt,bridge,now))
                    except (ValueError,TypeError,KeyError,OverflowError,UnicodeError):bad+=1
                spool.commit_pull(frame,records,bad)
                try:spool.drain(ch,source)
                except RuntimeError:state="draining"
                if state=="healthy" and frame["more"]:state="catching_up"
            backoff=2
        except (OSError,ValueError,RuntimeError,TypeError,KeyError,UnicodeError,OverflowError,subprocess.TimeoutExpired,sqlite3.Error):
            state="disconnected";backoff=min(60,backoff*2)
        if state=="healthy" and not spool.get("remote_more") and spool.size()[0]==0:
            spool.put("covered_through",max(0,spool.get("remote_observed",0)-1))
        emit_status(spool,status,state)
        if args.once:return 0 if state in ("healthy","catching_up") else 1
        time.sleep(0.1 if state=="catching_up" else backoff)
if __name__=="__main__":sys.exit(main())
