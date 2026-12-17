#!/usr/bin/python3
"""Read-only preflight for a dedicated fresh host or an incomplete pilot."""
import errno
import glob
import os
from pathlib import Path
import stat
import subprocess
import sys

PREFIXES = (
    "/usr", "/usr/local", "/usr/local/sbin", "/usr/local/lib",
    "/etc", "/etc/systemd", "/etc/systemd/system", "/etc/sudoers.d",
    "/var", "/var/www", "/opt", "/var/lib", "/var/backups",
)
ARTIFACTS = (
    "/etc/frontmail", "/etc/raspifrontmail-monitor.conf",
    "/var/www/raspifrontmail", "/opt/raspifrontmail",
    "/var/lib/frontmail", "/var/backups/frontmail",
    "/usr/local/lib/frontmail", "/usr/local/sbin/frontmail-*",
    "/usr/local/sbin/monitor-raspifrontmail.py",
    "/etc/sudoers.d/frontmail-*", "/etc/systemd/system/frontmail-*",
    "/etc/systemd/system/raspifrontmail-*",
    "/etc/systemd/system/postfix.service.d/frontmail-recuperation.conf",
    "/etc/systemd/system/apache2.service.d/frontmail-compatibilite.conf",
    "/etc/systemd/system/clamav-milter-fetchmail.service",
    "/etc/systemd/system/spamass-milter-fetchmail.service",
    "/etc/postfix/main.cf", "/etc/postfix/relay_recipients*",
    "/etc/postfix/frontmail_sasl_passwd*", "/etc/default/spamass-milter-fetchmail",
)
PACKAGES = (
    "postfix", "postfix-pcre", "apache2", "mariadb-server", "mariadb-client",
    "spamassassin", "spamd", "spamass-milter", "clamav", "clamav-daemon",
    "clamav-freshclam", "clamav-milter", "fetchmail",
)
ABSENT_ACL = {errno.ENODATA, errno.ENOTSUP, errno.EOPNOTSUPP}

def protection(path, *, directory=False, required=False, default_acl=True):
    try:
        info = path.lstat()
    except FileNotFoundError:
        return f"Absent : {path}" if required else None
    if not (stat.S_ISDIR(info.st_mode) if directory else stat.S_ISREG(info.st_mode)):
        return f"Type inattendu (lien ou fichier special) : {path}"
    if info.st_uid != 0 or info.st_mode & 0o022:
        return f"Permissions non conformes : {path} (uid={info.st_uid}, mode={stat.S_IMODE(info.st_mode):04o})"
    # The group-class mode bits include the POSIX ACL mask. Default ACLs on
    # directories are checked separately, including on minimal systems without getfacl.
    if directory and default_acl:
        try:
            if os.getxattr(path, "system.posix_acl_default", follow_symlinks=False):
                return f"ACL par defaut presente : {path}"
        except OSError as exc:
            if exc.errno not in ABSENT_ACL:
                return f"Lecture ACL impossible : {path} ({exc})"
    return None

def privileged_files(repo, root=Path("/")):
    def at(path):
        return root / path.lstrip("/")
    expected = {p.name for p in (repo/"usr/local/sbin").glob("frontmail-*")} - {"frontmail-export-github"}
    expected.add("monitor-raspifrontmail.py")
    lib = at("/usr/local/lib/frontmail")
    expected_lib = {p.relative_to(repo/"usr/local/lib/frontmail").as_posix()
                    for p in (repo/"usr/local/lib/frontmail").rglob("*") if p.is_file()}
    issues = []
    for path in [*at("/usr/local/sbin").glob("frontmail-*"), at("/usr/local/sbin/monitor-raspifrontmail.py")]:
        if not os.path.lexists(path):
            continue
        if path.name not in expected:
            issues.append(f"Script Frontmail inattendu : {path}")
        issue = protection(path)
        if issue:
            issues.append(issue)
    if os.path.lexists(lib):
        issue = protection(lib, directory=True)
        if issue:
            issues.append(issue)
            return issues
        for path in lib.rglob("*"):
            rel = path.relative_to(lib)
            is_dir = path.is_dir() and not path.is_symlink()
            if is_dir:
                if rel.as_posix() != "supervision" and rel.as_posix() != "__pycache__":
                    issues.append(f"Repertoire Frontmail inattendu : {path}")
            elif rel.as_posix() not in expected_lib and not (
                rel.parent.as_posix() == "__pycache__" and path.suffix == ".pyc"
            ):
                issues.append(f"Bibliotheque Frontmail inattendue : {path}")
            issue = protection(path, directory=is_dir)
            if issue:
                issues.append(issue)
    return issues

def check(repo, mode, state):
    issues = []
    for p in PREFIXES:
        issue = protection(Path(p), directory=True)
        if issue:
            issues.append(issue)
    if os.path.lexists(state):
        issue = protection(state, directory=True)
        if issue:
            issues.append(issue)
            return issues
        if stat.S_IMODE(state.lstat().st_mode) != 0o700:
            issues.append(f"Repertoire d'etat non prive : {state}")
        if os.path.lexists(state/"lock"):
            issue = protection(state/"lock")
            if issue:
                issues.append(issue)
        if os.path.lexists(state / "complete"):
            issues.append("Installation deja terminee : utiliser verify.sh, pas install.sh.")
            return issues
    if mode == "--resume" or (mode == "--check" and (state/"settings.json").is_file()):
        issue = protection(state/"settings.json", required=True)
        if issue:
            issues.append(issue)
        issues.extend(privileged_files(repo))
        return issues
    if (state/"settings.json").exists():
        issues.append("Installation incomplete : utiliser --resume.")
        return issues
    for pattern in ARTIFACTS:
        for path in glob.glob(pattern):
            issues.append(f"Vestige ou configuration existante : {path}")
    if os.path.lexists(state):
        # A cancelled prompt may leave only the lock file and the root-only state directory.
        for path in state.iterdir():
            if path.name != "lock":
                issues.append(f"Etat d'installation inattendu : {path}")
    result = subprocess.run(["dpkg-query", "-W", "-f=${Package}\t${db:Status-Status}\n", *PACKAGES],
                            capture_output=True, text=True)
    for line in result.stdout.splitlines():
        pkg, sep, status = line.partition("\t")
        if sep and status not in ("not-installed", ""):
            issues.append(f"Paquet serveur deja present ou residuel : {pkg} ({status})")
    result = subprocess.run(["dpkg", "--audit"], capture_output=True, text=True)
    if result.returncode or result.stdout.strip():
        issues.append("DPKG non conforme : consulter sudo dpkg --audit.")
    return issues

if __name__ == "__main__":
    if len(sys.argv) != 4 or sys.argv[2] not in ("install", "--check", "--resume"):
        sys.exit(2)
    issues = check(Path(sys.argv[1]), sys.argv[2], Path(sys.argv[3]))
    for issue in issues:
        print("[ERREUR] " + issue, file=sys.stderr)
    if issues:
        print("Aucun nettoyage automatique. Verifier la machine ou restaurer une copie vierge.", file=sys.stderr)
        sys.exit(1)
    print("[OK] Precontrole permissions, ACL et installations existantes.")
