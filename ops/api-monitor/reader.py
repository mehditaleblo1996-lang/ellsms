#!/usr/bin/env python3
"""Private read-only analytics service. Bounded normalized queries and shared cache."""
import collections, datetime as dt, hmac, http.server, ipaddress, json, os, re, threading, time
from pathlib import Path
from common import BINS, ROUTES, ROUTE_SET, METHODS, ClickHouse, percentiles, secret
RANGES={"1h":3600,"24h":86400,"7d":604800,"30d":2592000}
BUCKETS={"1h":60,"24h":300,"7d":1800,"30d":7200}
STATUS=("all","2xx","3xx","4xx","429","499","5xx","502","504")
RAW_HIST='array('+', '.join(f'countIf(total_ms <= {b})' for b in BINS)+')'
FIELD_NAMES=("n","s2","s3","s4","s429","s499","s5","s502","s504")
CACHE_LIMIT=32
CACHE_TTL=2
TOP_TTL=15
LIMITS=threading.BoundedSemaphore(2)

def normalized(src):
    if not isinstance(src,dict) or set(src)-{"range","route","method","status","ip","ip_hash","organization_id","api_key_id","user_id","authenticated_user_id","reveal"}:raise ValueError("invalid filters")
    out={"range":src.get("range","1h"),"route":src.get("route","all"),"method":src.get("method","all"),"status":src.get("status","all"),"reveal":src.get("reveal",False)}
    if out["range"] not in RANGES or out["route"] not in ROUTE_SET|{"all"} or out["method"] not in METHODS+("all",) or out["status"] not in STATUS or type(out["reveal"]) is not bool:raise ValueError("invalid filters")
    if src.get("ip"):
        out["ip"]=ipaddress.ip_address(src["ip"]).compressed
        if "%" in out["ip"]:raise ValueError("invalid IP")
    if src.get("ip_hash"):
        if not isinstance(src["ip_hash"],str) or not re.fullmatch(r"[a-f0-9]{20}",src["ip_hash"]):raise ValueError("invalid pseudonym")
        out["ip_hash"]=src["ip_hash"]
    for k in ("organization_id","api_key_id","user_id","authenticated_user_id"):
        if src.get(k):
            if not re.fullmatch(r"[1-9][0-9]{0,18}",str(src[k])) or int(src[k])>=2**63:raise ValueError("invalid internal ID")
            out[k]=int(src[k])
    if has_private(out) and out["range"]=="30d":raise ValueError("private raw filters are limited to seven days")
    if out.get("ip") and out.get("ip_hash"):raise ValueError("select IP or pseudonym, not both")
    return out

def has_private(f):return any(k in f for k in ("ip","ip_hash","organization_id","api_key_id","user_id","authenticated_user_id"))

def where(f,raw,start,end):
    time_col="ts" if raw else "minute"
    # The upper retention restriction is enforced in reads as well as TTL (merges are asynchronous).
    cond=[f"{time_col} >= toDateTime({{start:String}},'UTC')",f"{time_col} < toDateTime({{end:String}},'UTC')",f"{time_col} >= now('UTC') - INTERVAL {7 if raw else 90} DAY"]
    params={"start":fmt(start),"end":fmt(end)}
    for k in ("route","method"):
        if f[k]!="all":cond.append(k+"={"+k+":String}");params[k]=f[k]
    status=f["status"]
    if status!="all":
        if status.endswith("xx"):
            n=int(status[0])*100;cond.extend([f"status>={n}",f"status<{n+100}"])
        else:cond.append("status={status:UInt16}");params["status"]=int(status)
    if raw:
        for k,col,typ in (("ip","ip","String"),("ip_hash","ip_hash","String"),("organization_id","organization_id","UInt64"),("api_key_id","api_key_id","UInt64"),("user_id","key_creator_user_id","UInt64"),("authenticated_user_id","authenticated_user_id","UInt64")):
            if k in f:cond.append(f"{col}={{{k}:{typ}}}");params[k]=f[k]
    return " AND ".join(cond),params

def fmt(epoch):return dt.datetime.fromtimestamp(epoch,dt.timezone.utc).strftime("%Y-%m-%d %H:%M:%S")
def epoch(value):
    if isinstance(value,(int,float)):return int(value)
    return int(dt.datetime.fromisoformat(value).replace(tzinfo=dt.timezone.utc).timestamp())
def metrics(raw):
    fn="countIf" if raw else "sumIf"
    def event_count(cond):return f"{fn}({cond})" if raw else f"{fn}(n,{cond})"
    s=["count() AS n" if raw else "sum(n) AS req_n"]
    for alias,cond in (("s2","status>=200 AND status<300"),("s3","status>=300 AND status<400"),("s4","status>=400 AND status<500"),("s429","status=429"),("s499","status=499"),("s5","status>=500 AND status<600"),("s502","status=502"),("s504","status=504")):
        s.append(event_count(cond)+" AS "+alias)
    s += ["sum(total_ms) AS total_sum","sum(ifNull(upstream_ms,0)) AS upstream_sum","count(upstream_ms) AS upstream_n",RAW_HIST+" AS hist"] if raw else ["sum(total_sum) AS ms_sum","sum(upstream_sum) AS up_sum","sum(upstream_n) AS up_n","sumForEach(hist) AS latency_hist"]
    return ",".join(s)
def small_metrics(raw):
    fn="countIf" if raw else "sumIf"
    def c(cond):return f"{fn}({cond})" if raw else f"{fn}(n,{cond})"
    return ("count()" if raw else "sum(n)")+" AS n,"+c("status=429")+" AS s429,"+c("status>=500 AND status<600")+" AS s5"
def metric_row(row):
    d={k:int(row.get("req_n" if k=="n" and "req_n" in row else k,0) or 0) for k in FIELD_NAMES}
    d.update({"total_sum":float(row.get("ms_sum",row.get("total_sum",0)) or 0),"upstream_sum":float(row.get("up_sum",row.get("upstream_sum",0)) or 0),"upstream_n":int(row.get("up_n",row.get("upstream_n",0)) or 0),"hist":[int(x) for x in row.get("latency_hist",row.get("hist",[])) ]})
    return d
def combine(rows):
    d={k:0 for k in FIELD_NAMES};d.update(total_sum=0.0,upstream_sum=0.0,upstream_n=0,hist=[0]*len(BINS))
    for raw in rows:
        a=metric_row(raw)
        for k in FIELD_NAMES+("total_sum","upstream_sum","upstream_n"):d[k]+=a[k]
        for i,v in enumerate(a["hist"]):d["hist"][i]+=v
    return finish(d)
def finish(d):
    n=d["n"];u=d["upstream_n"]
    d["avg_ms"]=round(d["total_sum"]/n,1) if n else None
    d["avg_upstream_ms"]=round(d["upstream_sum"]/u,1) if u else None
    d["p50"],d["p95"],d["p99"]=percentiles(d["hist"],n)
    return d

class Cache:
    def __init__(self):
        self.lock=threading.Lock();self.data=collections.OrderedDict();self.flight={}
    def get(self,key,ttl,make):
        now=time.monotonic()
        with self.lock:
            old=self.data.get(key)
            if old and now-old[0]<ttl:
                self.data.move_to_end(key);return old[1],True
            if key in self.flight:
                if old and now-old[0]<max(ttl*6,20):return old[1],True
                evt=self.flight[key];creator=False
            else:
                evt=self.flight[key]=threading.Event();creator=True
        if not creator:
            if not evt.wait(5):raise RuntimeError("analytics busy")
            with self.lock:
                got=self.data.get(key)
                if got:return got[1],True
            raise RuntimeError("analytics unavailable")
        try:
            if not LIMITS.acquire(timeout=.3):raise RuntimeError("analytics busy")
            try:result=make()
            finally:LIMITS.release()
            with self.lock:
                self.data[key]=(time.monotonic(),result);self.data.move_to_end(key)
                while len(self.data)>CACHE_LIMIT:self.data.popitem(last=False)
            return result,False
        finally:
            with self.lock:self.flight.pop(key,None);evt.set()
CACHE=Cache()
TOP_CACHE=Cache()
def status_now(path):
    try:
        x=json.loads(Path(path).read_text());stamp=int(x["updated_at"])
        if time.time()-stamp>20:x["state"]="collector_stale"
        return x
    except (OSError,ValueError,TypeError,KeyError):return {"state":"unconfigured_or_disconnected","updated_at":None}

def covered(bucket,bucket_end,status):
    try:return bool(status.get("coverage_start")) and bucket>=epoch(status["coverage_start"]) and bucket_end<=int(status.get("covered_through",0))
    except (ValueError,TypeError):return False

def fill(rows,start,end,step,status):
    grouped={epoch(r["bucket"]):r for r in rows}
    out=[]
    for bucket in range(start,end,step):
        r=grouped.get(bucket);is_complete=covered(bucket,bucket+step,status)
        if r:
            x={k:int(r.get("req_n" if k=="n" and "req_n" in r else k,0) or 0) for k in FIELD_NAMES};x["rps"]=round(x["n"]/step,3)
        elif is_complete:
            x={k:0 for k in FIELD_NAMES};x["rps"]=0
        else:
            x={k:None for k in FIELD_NAMES};x["rps"]=None
        x.update(bucket=bucket,complete=is_complete);out.append(x)
    return out

def table_ids(row):
    # JSON values from ClickHouse may be encoded strings. Never return the signature, raw log or query.
    return {k:str(v) if k=="authenticated_user_id" else int(v) if k in ("n","s2","s429","s5","organization_id","api_key_id","user_id","status") else v for k,v in row.items()}

class Analytics:
    def __init__(self,ch,status_path):self.ch=ch;self.status_path=status_path
    def snapshot(self,f):
        status=status_now(self.status_path)
        now=int(time.time())
        identity_ready=self.ch.identity_schema()
        if "authenticated_user_id" in f and not identity_ready:
            return {"state":"identity_schema_pending","collector":status,"identity_schema":False}
        key=json.dumps([f,identity_ready],sort_keys=True,separators=(",",":"))
        result,cached=CACHE.get(key,CACHE_TTL,lambda:self.summary(f,now,status))
        # Expensive top analytics are separate, bounded and cached for 15s per normalized filter.
        try:
            top,top_cached=TOP_CACHE.get(key,TOP_TTL,lambda:self.top(f,now,identity_ready))
        except RuntimeError:
            top={"state":"query_limit_or_unavailable","routes":[],"ips":[],"accounts":[],"actors":[],"by_ip_route":[],"events":[],"window_seconds":3600};top_cached=False
        return {**result,"top":top,"cached":cached,"top_cached":top_cached,"collector":status,"routes":ROUTES,"generated_at":int(time.time()),"raw_days":7,"summary_days":90,"quantile_kind":"cumulative_histogram_upper_bound","identity_schema":identity_ready}
    def summary(self,f,now,status):
        raw=has_private(f);step=BUCKETS[f["range"]]
        end=now//step*step;start=end-RANGES[f["range"]]
        # Bound aligned bucket start/end so every history interval is complete duration; current
        # partial buckets are explicitly omitted. For 30d, 2h resolution; live remains per second.
        w,params=where(f,raw,start,end)
        table="events FINAL" if raw else "minutes FINAL"
        col="ts" if raw else "minute"
        sql=f"SELECT toStartOfInterval({col},INTERVAL {step} SECOND) AS bucket,{metrics(raw)} FROM api_monitor.{table} WHERE {w} GROUP BY bucket ORDER BY bucket"
        rows=self.ch.select(sql,params)
        history=fill(rows,start,end,step,status)
        # Exact one-second buckets from raw events; no full 1h scan for live polling.
        live_end=now;live_start=now-60
        lw,lp=where(f,True,live_start,live_end)
        live_rows=self.ch.select("SELECT toStartOfSecond(ts) AS bucket,count() AS n,countIf(status>=200 AND status<300) AS s2,countIf(status>=300 AND status<400) AS s3,countIf(status>=400 AND status<500) AS s4,countIf(status=429) AS s429,countIf(status=499) AS s499,countIf(status>=500 AND status<600) AS s5,countIf(status=502) AS s502,countIf(status=504) AS s504 FROM api_monitor.events FINAL WHERE "+lw+" GROUP BY bucket ORDER BY bucket",lp)
        live=fill(live_rows,live_start,live_end,1,status)
        total=combine(rows)
        # Exact completed HTTP request count per IP/method/route in a single fully observed second.
        # Not a rolling average; never pretend zero if coverage is stale, incomplete or disconnected.
        second={"state":"unknown","bucket":None,"rows":[]}
        watermark=status.get("covered_through",0)
        if status.get("state")=="healthy" and isinstance(watermark,int):
            candidate=min(now-1,watermark-1)
            if now-candidate<=6 and covered(candidate,candidate+1,status):
                sw,sp=where(f,True,candidate,candidate+1)
                ip="ip" if f["reveal"] else "ip_mask"
                sql=f"SELECT {ip} AS ip_label,ip_hash,route,method,count() AS n,countIf(status>=200 AND status<300) AS s2,countIf(status=429) AS s429,countIf(status>=500 AND status<600) AS s5,round(avg(total_ms),1) AS avg_ms FROM api_monitor.events FINAL WHERE {sw} GROUP BY {ip},ip_hash,route,method ORDER BY n DESC LIMIT 40"
                sr=self.ch.select(sql,sp)
                second={"state":"ok","bucket":candidate,"rows":[table_ids(r) for r in sr]}
        return {"state":"ok","filter":f,"history":history,"live":live,"second":second,"totals":total,"window":{"start":start,"end":end,"bucket_seconds":step,"raw":raw,"coverage_complete":covered(start,end,status)},"snapshot_at":now}
    def top(self,f,now,identity_ready=True):
        # Top IPs/accounts are expressly a 1h raw window, even with 30d history. No cardinality
        # explosion or IP retention in aggregate table. Filters on private IDs use this same
        # bounded recent table; chart filter still honors chosen raw range (≤7d).
        end=now;start=end-3600
        w,ps=where(f,True,start,end)
        ip="ip" if f["reveal"] else "ip_mask"
        cols=f"{ip} AS ip_label,ip_hash"
        base=" FROM api_monitor.events FINAL WHERE "+w
        by_ip=self.ch.select(f"SELECT {cols},{small_metrics(True)}"+base+f" GROUP BY {ip},ip_hash ORDER BY n DESC LIMIT 20",ps)
        by_route=self.ch.select("SELECT route,method,"+small_metrics(True)+base+" GROUP BY route,method ORDER BY n DESC LIMIT 20",ps)
        account=self.ch.select("SELECT organization_id,api_key_id,key_creator_user_id AS user_id,"+small_metrics(True)+base+" AND api_key_id>0 GROUP BY organization_id,api_key_id,user_id ORDER BY n DESC LIMIT 25",ps)
        actors=[]
        if identity_ready:
            actors=self.ch.select("SELECT authenticated_user_id,auth_kind,organization_id,"+small_metrics(True)+base+" AND authenticated_user_id>0 GROUP BY authenticated_user_id,auth_kind,organization_id ORDER BY n DESC LIMIT 25",ps)
        # Last 60 seconds table mirrors live CLI: exact counts and avg RPS per IP+route.
        lw,lp=where(f,True,end-60,end)
        grouped=self.ch.select(f"SELECT {cols},route,method,{small_metrics(True)} FROM api_monitor.events FINAL WHERE {lw} GROUP BY {ip},ip_hash,route,method ORDER BY n DESC LIMIT 40",lp)
        events=[]
        if has_private(f):
            identity_cols="authenticated_user_id,auth_kind" if identity_ready else "toUInt64(0) AS authenticated_user_id,if(api_key_id>0,'api_key','unknown') AS auth_kind"
            v=self.ch.select(f"SELECT ts,route,method,status,total_ms,upstream_ms,{cols},organization_id,api_key_id,key_creator_user_id AS user_id,{identity_cols} FROM api_monitor.events FINAL WHERE {lw} ORDER BY ts DESC LIMIT 100",lp)
            events=[table_ids(x) for x in v]
        return {"state":"ok","window_seconds":3600,"live_table_seconds":60,"generated_at":now,"routes":[table_ids(x) for x in by_route],"ips":[table_ids(x) for x in by_ip],"accounts":[table_ids(x) for x in account],"actors":[table_ids(x) for x in actors],"by_ip_route":[table_ids(x) for x in grouped],"events":events}

class Handler(http.server.BaseHTTPRequestHandler):
    server_version="ELLSMSMonitor"
    def log_message(self,*args):pass # URLs, filters, token and query details never logged
    def send(self,status,data):
        body=json.dumps(data,ensure_ascii=False,separators=(",",":"),allow_nan=False).encode()
        self.send_response(status);self.send_header("Content-Type","application/json; charset=utf-8");self.send_header("Cache-Control","no-store");self.send_header("Content-Length",str(len(body)));self.end_headers();self.wfile.write(body)
    def do_GET(self):
        if self.path=="/health":return self.send(200,{"ok":True})
        self.send(404,{"error":"not_found"})
    def do_POST(self):
        if self.path!="/snapshot":return self.send(404,{"error":"not_found"})
        token=self.headers.get("X-ELLSMS-Monitor-Reader","")
        if not hmac.compare_digest(token,self.server.token):return self.send(403,{"error":"forbidden"})
        try:
            n=int(self.headers.get("Content-Length","0"))
            if not 0<n<=4096:raise ValueError("invalid length")
            self.connection.settimeout(4)
            f=normalized(json.loads(self.rfile.read(n)))
        except (ValueError,TypeError,UnicodeError,KeyError,OSError):return self.send(400,{"error":"invalid_filter"})
        try:return self.send(200,self.server.analytics.snapshot(f))
        except RuntimeError:return self.send(503,{"error":"query_limit_or_disconnected","collector":status_now(self.server.analytics.status_path)})
        except (ValueError,TypeError,KeyError,OverflowError):return self.send(503,{"error":"analytics_unavailable"})
class ReaderServer(http.server.ThreadingHTTPServer):
    daemon_threads=True
    request_queue_size=32
def main():
    ch=ClickHouse("monitor_reader",secret(os.environ.get("API_MONITOR_READER_PASSWORD_FILE","/secrets/ch-password")),os.environ.get("API_MONITOR_CH_URL"))
    srv=ReaderServer(("0.0.0.0",8099),Handler)
    srv.token=secret(os.environ.get("API_MONITOR_READER_TOKEN_FILE","/secrets/reader-token"))
    srv.analytics=Analytics(ch,os.environ.get("API_MONITOR_COLLECTOR_STATUS","/status/collector.json"))
    srv.serve_forever()
if __name__=="__main__":main()
