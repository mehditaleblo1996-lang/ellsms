#!/usr/bin/env python3
"""Root-only, one-time secrets generation. Prints only paths and public SSH key."""
import hashlib, os, secrets, subprocess, sys
from pathlib import Path
if len(sys.argv)!=2 or os.geteuid()!=0:raise SystemExit("usage: sudo setup-secrets.py /etc/ellsms-api-monitor/{staging,production}")
p=Path(sys.argv[1])
if not p.is_absolute() or p.parent!=Path("/etc/ellsms-api-monitor") or p.name not in ("staging","production"):raise SystemExit("invalid secret directory")
os.umask(0o077)
p.mkdir(parents=True,exist_ok=False)
def directory(name,uid,gid,mode=0o700):
    d=p/name;d.mkdir(mode=mode);os.chown(d,uid,gid);os.chmod(d,mode);return d
def write(path,val,uid,gid,mode=0o400):
    with path.open('x') as f:f.write(val+'\n')
    os.chown(path,uid,gid);os.chmod(path,mode)
def token():return secrets.token_hex(32)
app=directory("app",0,33,0o750);c=directory("collector",10001,10001);r=directory("reader",10002,10002);ch=directory("clickhouse",0,0,0o755)
bridge=token();reader=token();writer_pw=token();reader_pw=token()
for path,value,uid,gid,mode in [(app/'bridge-token',bridge,0,33,0o440),(app/'reader-token',reader,0,33,0o440),(c/'bridge-token',bridge,10001,10001,0o400),(c/'ip-salt',token(),10001,10001,0o400),(c/'ch-password',writer_pw,10001,10001,0o400),(r/'ch-password',reader_pw,10002,10002,0o400),(r/'reader-token',reader,10002,10002,0o400)]:
    write(path,value,uid,gid,mode)
subprocess.run(["ssh-keygen","-q","-t","ed25519","-N","","-C",f"ellsms-monitor-{p.name}","-f",str(c/"id_ed25519")],check=True)
os.chown(c/"id_ed25519",10001,10001);os.chmod(c/"id_ed25519",0o400)
write(c/"known_hosts","",10001,10001)
def sha(x):return hashlib.sha256(x.encode()).hexdigest()
xml=f'''<clickhouse>
<profiles>
 <monitor_read><readonly>1</readonly><max_execution_time>6</max_execution_time><max_threads>4</max_threads><max_memory_usage>536870912</max_memory_usage><max_rows_to_read>25000000</max_rows_to_read><max_result_rows>2000</max_result_rows></monitor_read>
 <monitor_write><max_execution_time>25</max_execution_time><max_threads>4</max_threads><max_memory_usage>805306368</max_memory_usage><log_queries>0</log_queries></monitor_write>
</profiles>
<users>
 <default><networks replace="replace"><ip>127.0.0.1</ip><ip>::1</ip></networks></default>
 <monitor_reader><password_sha256_hex>{sha(reader_pw)}</password_sha256_hex><networks><ip>::/0</ip></networks><profile>monitor_read</profile><quota>default</quota><grants><query>GRANT SELECT ON api_monitor.events</query><query>GRANT SELECT ON api_monitor.minutes</query></grants></monitor_reader>
 <monitor_writer><password_sha256_hex>{sha(writer_pw)}</password_sha256_hex><networks><ip>::/0</ip></networks><profile>monitor_write</profile><quota>default</quota><grants><query>GRANT SELECT, INSERT ON api_monitor.events</query><query>GRANT SELECT, INSERT ON api_monitor.minutes</query></grants></monitor_writer>
</users>
</clickhouse>'''
write(ch/"monitor-users.xml",xml,0,0,0o444)
print("Created:",p)
print("SSH PUBLIC key:",(c/"id_ed25519.pub").read_text().strip())
print("Pin verified edge host key in collector/known_hosts before starting.")
