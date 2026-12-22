#!/usr/bin/env python3
"""Forced-command SSH reader. No shell, path or command is supplied by the SSH client."""
import base64, hashlib, json, os, re, stat, sys, time
from pathlib import Path

CONFIG = "/etc/ellsms-api-monitor/edge.json"
PRODUCTION_CONFIG = "/etc/ellsms-api-monitor/production-edge.json"
PRODUCTION_LOG = Path("/var/log/nginx/ellsms-monitor-prod/api-access.log")
MAX_REQUEST = 4096
MAX_BYTES = 2 * 1024 * 1024
MAX_LINES = 4000
MAX_LINE = 8192
MAX_BACKFILL = 16 * 1024 * 1024
ANCHOR = 64

def helper_config(argv):
    # Only the locally installed root-owned forced-command may choose environment.
    # SSH_ORIGINAL_COMMAND is independently constrained to pull-v1.
    if argv == []: return CONFIG, False
    if argv == ["--production"]: return PRODUCTION_CONFIG, True
    raise ValueError("invalid helper mode")

def allowed_log(log,production=False):
    if production: return log == PRODUCTION_LOG
    return (log.is_absolute() and log.parent in (Path("/var/log/nginx"),Path("/var/log/nginx/ellsms-monitor"))
            and re.fullmatch(r"[a-zA-Z0-9][a-zA-Z0-9._-]{0,80}\.log",log.name) is not None)

def read_config(path=CONFIG,production=False):
    fd = os.open(path, os.O_RDONLY | os.O_NOFOLLOW)
    with os.fdopen(fd, 'r', encoding='utf8') as f:
        st = os.fstat(f.fileno())
        if not stat.S_ISREG(st.st_mode) or st.st_uid != 0 or st.st_mode & 0o022:
            raise ValueError("unsafe config ownership")
        cfg = json.load(f)
    log = Path(cfg["log"])
    if not allowed_log(log,production):
        raise ValueError("invalid configured log path")
    return log

def open_regular(path):
    fd = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
    st = os.fstat(fd)
    if not stat.S_ISREG(st.st_mode):
        os.close(fd); raise ValueError("not a regular file")
    return os.fdopen(fd, "rb"), st

def files_for(log):
    # Fixed basename + numeric uncompressed rotation suffix. Compressed logs are never decompressed remotely.
    entries = []
    for n in range(33):
        p = log if n == 0 else log.with_name(log.name + "." + str(n))
        try:
            f, st = open_regular(p); f.close()
            entries.append((n,p,st.st_dev,st.st_ino))
        except (OSError,ValueError):
            continue
    return sorted(entries, reverse=True)

def hash_bytes(v):
    return hashlib.sha256(v).hexdigest()

def anchor(f, offset):
    f.seek(max(0,offset-ANCHOR))
    return hash_bytes(f.read(min(ANCHOR,offset)))

def stream_id(f, st, previous=""):
    f.seek(0)
    # First line is stable after append; new generation includes prior generation when copytruncate detected.
    prefix = f.readline(ANCHOR)
    return hash_bytes(f"{st.st_dev}:{st.st_ino}:{previous}:".encode()+prefix)[:32]

def cursor(f, st, offset, stream, discard=False):
    return {"dev":st.st_dev,"ino":st.st_ino,"offset":offset,"stream":stream,"anchor":anchor(f,offset),"discard":discard}

def valid_cursor(c):
    if not isinstance(c,dict): return False
    return (set(c)=={"dev","ino","offset","stream","anchor","discard"} and
        all(type(c[k]) is int and 0 <= c[k] < 2**63 for k in ("dev","ino","offset")) and
        isinstance(c["stream"],str) and re.fullmatch(r"[0-9a-f]{32}",c["stream"]) and
        isinstance(c["anchor"],str) and re.fullmatch(r"[0-9a-f]{64}",c["anchor"]) and type(c["discard"]) is bool)

def pull(log, req):
    if not isinstance(req,dict) or set(req)-{"cursor","read_from","backfill_bytes","max_lines"}: raise ValueError("invalid request")
    c=req.get("cursor")
    if c is not None and not valid_cursor(c): raise ValueError("invalid cursor")
    mode=req.get("read_from","end")
    if mode not in ("end","backfill"): raise ValueError("invalid read mode")
    limit=req.get("backfill_bytes",MAX_BACKFILL)
    nlines=req.get("max_lines",MAX_LINES)
    if type(limit) is not int or not 1 <= limit <= MAX_BACKFILL or type(nlines) is not int or not 1 <= nlines <= MAX_LINES: raise ValueError("invalid limits")
    observed_at=int(time.time())
    entries=files_for(log)
    if not entries or not any(e[0]==0 for e in entries):
        raise FileNotFoundError("active log unavailable")
    gap=None; dropped=0; initial_skipped=0
    idx = next((i for i,e in enumerate(entries) if c and (e[2],e[3]) == (c["dev"],c["ino"])),None)
    if c is None:
        idx=len(entries)-1
    elif idx is None:
        # Cursor's inode was rotated/compressed or deleted before it was drained. Recover available files.
        idx=0;gap="rotation_gap"
    _,path,dev,ino=entries[idx]
    f,st=open_regular(path)
    try:
        # Re-open races with logrotate are retried, not mistaken for truncation.
        if (st.st_dev,st.st_ino)!=(dev,ino): raise RuntimeError("rotation race")
        discard=False
        if c is None:
            pos=st.st_size if mode=="end" else max(0,st.st_size-limit)
            if pos:
                # Align to next newline boundary if starting inside a record. End mode skips an
                # unfinished old fragment without treating the deliberate initial skip as a loss.
                f.seek(pos-1); previous_byte=f.read(1)
                if previous_byte!=b"\n":
                    if mode=="end":
                        discard=True
                    else:
                        f.seek(pos); fragment=f.readline(MAX_LINE+1);pos=f.tell()
                        discard=not fragment.endswith(b"\n")
            initial_skipped=pos
            stream=stream_id(f,st)
        elif gap:
            pos=0;stream=stream_id(f,st)
        elif c["offset"]>st.st_size or c["anchor"]!=anchor(f,c["offset"]):
            # Inode remained but bytes before its committed offset changed: copytruncate/overwrite.
            # Tail of the old copy is not recoverable reliably, explicitly mark a gap and restart.
            pos=0;stream=stream_id(f,st,c["stream"]);gap="copytruncate_or_overwrite"
        else:
            pos=c["offset"];stream=c["stream"];discard=c["discard"]
        f.seek(pos)
        consumed=0; items=[]; incomplete=False
        while len(items)<nlines and consumed<MAX_BYTES:
            off=f.tell()
            line=f.readline(min(MAX_LINE+1,MAX_BYTES-consumed+1))
            if not line: break
            if len(line)>MAX_LINE or discard:
                if not discard: dropped+=1
                discard=not line.endswith(b"\n");consumed+=len(line);continue
            if not line.endswith(b"\n") and f.tell()>=st.st_size:
                if idx<len(entries)-1:
                    # Closed rotated file has a trailing damaged record.
                    dropped+=1;consumed+=len(line);gap=gap or "partial_rotated_record"
                else:
                    f.seek(off);incomplete=True;break
            elif not line.endswith(b"\n"):
                dropped+=1;discard=True;consumed+=len(line)
            else:
                items.append({"offset":off,"line":base64.b64encode(line[:-1]).decode("ascii")});consumed+=len(line)
        end=f.tell()
        next_cursor=cursor(f,st,end,stream,discard)
        # Re-stat after reading; if same inode was overwritten while reading, reject and retry.
        if os.fstat(f.fileno()).st_size<end: raise RuntimeError("truncate race")
        if c and gap is None and (c["dev"],c["ino"])==(dev,ino) and anchor(f,c["offset"])!=c["anchor"]: raise RuntimeError("overwrite race")
        if not items and end>=os.fstat(f.fileno()).st_size and idx<len(entries)-1:
            # Switch only after prior file drained, and return no items so all events in one response
            # share one immutable stream ID. Cursor transaction persists the switch before next pull.
            _,np,nd,ni=entries[idx+1];nf,nst=open_regular(np)
            try:
                if (nst.st_dev,nst.st_ino)!=(nd,ni): raise RuntimeError("rotation race")
                next_cursor=cursor(nf,nst,0,stream_id(nf,nst))
            finally:nf.close()
            more=True
        else:
            more=incomplete or idx<len(entries)-1 or end<os.fstat(f.fileno()).st_size and bool(items or discard)
        return {"version":1,"stream":stream,"items":items,"cursor":next_cursor,"gap":gap,"dropped":dropped,"initial_skipped":initial_skipped,"more":more,"pulled_at":observed_at}
    finally:f.close()

def main():
    # OpenSSH's forced-command supplies this environment variable; do not evaluate or relay it.
    if os.environ.get("SSH_ORIGINAL_COMMAND","") not in ("","pull-v1"):
        sys.exit(64)
    try:
        raw=sys.stdin.buffer.readline(MAX_REQUEST+1)
        if len(raw)>MAX_REQUEST or not raw.endswith(b"\n"):raise ValueError("invalid framing")
        req=json.loads(raw); cfg,production=helper_config(sys.argv[1:]); log=read_config(cfg,production)
        result=pull(log,req)
        sys.stdout.write(json.dumps(result,separators=(",",":"))+"\n")
    except (OSError,ValueError,RuntimeError,KeyError,TypeError):
        # No path, line, secret or remote console data ever in error responses.
        sys.stderr.write("edge pull unavailable or invalid request\n");sys.exit(1)
if __name__=="__main__":main()
