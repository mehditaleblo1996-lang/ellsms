#!/usr/bin/env python3
"""Container build gate for the actual numeric non-root runtime identities.
No network connection or application secrets are used."""
import os
import pwd
import grp
import stat
import subprocess
import sys
import tempfile
from pathlib import Path


def check_user(uid, name, ssh):
    account = pwd.getpwuid(uid)
    assert account.pw_name == name and account.pw_gid == uid
    assert grp.getgrgid(uid).gr_name == name
    assert account.pw_shell == "/usr/sbin/nologin"
    home = Path(account.pw_dir)
    assert home == Path("/home") / name
    st = home.stat()
    assert stat.S_ISDIR(st.st_mode) and st.st_uid == uid and st.st_gid == uid
    assert not st.st_mode & 0o022

    # Drop supplementary groups and privileges in a separate process before executing
    # getent or OpenSSH, so the checks match Docker's numeric USER and reader override.
    def drop_privileges():
        os.setgroups([])
        os.setgid(uid)
        os.setuid(uid)

    env = {**os.environ, "HOME": str(home), "USER": name, "LOGNAME": name}
    subprocess.run(
        [sys.executable, "-c",
         "import os,pwd; assert os.getuid()==os.geteuid()==int(os.environ['MONITOR_TEST_UID']); "
         "assert pwd.getpwuid(os.getuid()).pw_name==os.environ['USER']"],
        env={**env, "MONITOR_TEST_UID": str(uid)},
        preexec_fn=drop_privileges, check=True,
    )
    subprocess.run(["getent", "passwd", str(uid)], env=env, preexec_fn=drop_privileges, check=True)
    if ssh:
        subprocess.run(["ssh", "-G", "-F", "/dev/null", "-o", "BatchMode=yes", "localhost"],
                       env=env, preexec_fn=drop_privileges, check=True,
                       stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        with tempfile.TemporaryDirectory() as d:
            os.chown(d, uid, uid)
            key = str(Path(d) / "fixture")
            subprocess.run(["ssh-keygen", "-q", "-t", "ed25519", "-N", "", "-f", key],
                           env=env, preexec_fn=drop_privileges, check=True)
            assert Path(key).stat().st_uid == uid
            subprocess.run(["ssh-keygen", "-lf", key + ".pub"], env=env,
                           preexec_fn=drop_privileges, check=True, stdout=subprocess.DEVNULL)


if __name__ == "__main__":
    if os.geteuid() != 0:
        raise SystemExit("Run this regression in the image build before USER is set")
    check_user(10001, "ellsms-collector", ssh=True)
    check_user(10002, "ellsms-reader", ssh=False)
    print("Non-root container account regression: PASS")
