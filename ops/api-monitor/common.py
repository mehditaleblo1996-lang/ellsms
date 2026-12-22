"""Common strictly typed monitor schemas, normalization and ClickHouse HTTP client."""
import base64, datetime as dt, hashlib, hmac, ipaddress, json, math, os, re, urllib.parse, urllib.request, urllib.error
from pathlib import Path

UTC=dt.timezone.utc
RAW_DAYS=7
SUMMARY_DAYS=90
BINS=(1,2,5,10,20,50,100,200,300,500,750,1000,1500,2000,3000,5000,10000,30000,60000,120000,300000,3600000,86400000)
ROUTES=tuple(json.loads(Path(__file__).with_name("routes.json").read_text()))
ROUTE_SET=set(ROUTES)|{"/api/other"}
MATCHERS=[(re.compile("^"+re.escape(x).replace(r"\{id\}",r"[^/]+").replace(r"\{code\}",r"[^/]+").replace(r"\{ref\}",r"[^/]+")+"$"),x) for x in ROUTES]
METHODS=("GET","POST","PUT","PATCH","DELETE","HEAD","OPTIONS","OTHER")
SOURCE_RE=re.compile(r"^[A-Za-z0-9_-]{1,48}$")
ID_RE=re.compile(r"^[0-9a-f]{32}$")
PRINCIPAL_RE=re.compile(r"^([0-9a-f]{32}):([1-9][0-9]{0,18}):([1-9][0-9]{0,18}):([0-9]{1,19}):([0-9a-f]{64})$")

def secret(path):
    value=Path(path).read_text(encoding="utf-8").strip()
    if not re.fullmatch(r"[a-zA-Z0-9._~+/-]{32,128}",value):
        raise ValueError("invalid required secret")
    return value

def parse_timestamp(value, now):
    if isinstance(value,(int,float)) or (isinstance(value,str) and re.fullmatch(r"[0-9]{10}(?:\.[0-9]{1,6})?",value)):
        x=dt.datetime.fromtimestamp(float(value),UTC)
    elif isinstance(value,str):
        x=dt.datetime.fromisoformat(value.replace("Z","+00:00"))
        if x.tzinfo is None: raise ValueError("timestamp must have timezone")
        x=x.astimezone(UTC)
    else: raise ValueError("invalid timestamp")
    t=x.timestamp()
    if t<now-RAW_DAYS*86400 or t>now+300: raise ValueError("outside supported event window")
    return x.strftime("%Y-%m-%d %H:%M:%S.%f")[:-3]

def route_of(path):
    if not isinstance(path,str) or len(path)>2048:return "/api/other"
    p=path.split("?",1)[0].split("#",1)[0]
    if p.startswith("/api/mobile/v1/"):p=p.rstrip("/")
    if p in ROUTE_SET:return p
    for rx,tmpl in MATCHERS:
        if rx.fullmatch(p):return tmpl
    return "/sms/other" if p=="/sms" or p.startswith("/sms/") else "/api/other"

def numeric_seconds(value):
    if isinstance(value,bool):raise ValueError("duration")
    f=float(value)
    if not math.isfinite(f) or not 0<=f<=86400:raise ValueError("duration")
    return f*1000

def upstream_ms(value):
    if value in (None,"","-"):return None
    if isinstance(value,(int,float)):return numeric_seconds(value)
    # Nginx records retries/groups separated by comma and colon. Sum the known attempt
    # durations only when all tokens are present; otherwise unknown, never fake zero.
    tok=re.split(r"\s*[:,]\s*",str(value))
    if not tok or len(tok)>32 or any(x in ("","-") for x in tok):return None
    f=sum(numeric_seconds(x) for x in tok)
    return f if f<=86400000 else None

def identity_fields(principal,rid,bridge):
    if not isinstance(principal,str) or not isinstance(rid,str):return (0,0,0)
    m=PRINCIPAL_RE.fullmatch(principal)
    if not m or m[1]!=rid:return (0,0,0)
    expected=hmac.new(bridge.encode(),":".join(m.groups()[:4]).encode(),hashlib.sha256).hexdigest()
    ids=tuple(int(x) for x in m.groups()[1:4])
    if not hmac.compare_digest(expected,m[5]) or any(i>=2**63 for i in ids):return (0,0,0)
    return ids

def event(source,stream,item,salt,bridge,now):
    if not SOURCE_RE.fullmatch(source) or not ID_RE.fullmatch(stream):raise ValueError("source")
    offset=item["offset"]
    if type(offset) is not int or not 0<=offset<2**63:raise ValueError("offset")
    raw=base64.b64decode(item["line"],validate=True)
    if len(raw)>8192:raise ValueError("overlong")
    obj=json.loads(raw)
    if not isinstance(obj,dict):raise ValueError("record")
    ip=ipaddress.ip_address(obj["ip"]).compressed
    ipobj=ipaddress.ip_address(ip)
    # Reject IPv6 scope IDs, unsuitable for canonical identity/hash.
    if "%" in ip:raise ValueError("scope")
    status=int(obj["status"])
    if not 100<=status<=599:raise ValueError("status")
    if isinstance(obj["status"],bool) or not re.fullmatch(r"[0-9]{3}",str(obj["status"])):raise ValueError("status format")
    method=str(obj.get("method","OTHER")).upper();method=method if method in METHODS else "OTHER"
    org,key,creator=identity_fields(obj.get("principal",""),obj.get("request_id",""),bridge)
    # Do not persist request headers, raw line/path, query, user-agent, body, request ID or signature.
    return {"source":source,"event_id":hash_bytes(f"{source}:{stream}:{offset}"),"ts":parse_timestamp(obj["time"],now),
            "route":route_of(obj.get("uri","")),"method":method,"status":status,"total_ms":numeric_seconds(obj["request_time"]),
            "upstream_ms":upstream_ms(obj.get("upstream_time")),"ip":ip,
            "ip_mask":str(ipaddress.ip_network((ipobj,24 if ipobj.version==4 else 48),strict=False)),
            "ip_hash":hmac.new(salt.encode(),ip.encode(),hashlib.sha256).hexdigest()[:20],
            "organization_id":org,"api_key_id":key,"key_creator_user_id":creator}

def hash_bytes(x):return hashlib.sha256(x.encode()).hexdigest()
def minute_of(ts):return ts[:16]+":00"

def percentiles(hist,count):
    # All histogram bins are cumulative upper bounds; merge by element-wise sum.
    if not count:return [None,None,None]
    return [next((b for b,n in zip(BINS,hist) if int(n)>=math.ceil(count*q)),BINS[-1]) for q in (.5,.95,.99)]

class ClickHouse:
    def __init__(self,user,password,url=None):
        self.user=user;self.password=password
        self.url=url or "http://api-monitor-db:8123/"
    def run(self,query,params=None,data=None,timeout=10):
        qs={"database":"api_monitor","wait_end_of_query":"1"}
        for k,v in (params or {}).items():qs["param_"+k]=str(v)
        body=query.encode() if data is None else query.encode()+b"\n"+data
        req=urllib.request.Request(self.url+"?"+urllib.parse.urlencode(qs),data=body,headers={"X-ClickHouse-User":self.user,"X-ClickHouse-Key":self.password,"Content-Type":"text/plain; charset=utf-8"},method="POST")
        try:
            with urllib.request.urlopen(req,timeout=timeout) as response:
                out=response.read(12*1024*1024+1)
                if len(out)>12*1024*1024:raise RuntimeError("result too large")
                return out
        except (urllib.error.URLError, TimeoutError, OSError) as exc:
            # Never log HTTP error body/URL which may include exact IP and internal IDs.
            raise RuntimeError("clickhouse query unavailable") from exc
    def select(self,query,params=None):
        return json.loads(self.run(query+" FORMAT JSON",params))["data"]
