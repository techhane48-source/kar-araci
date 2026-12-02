"""Check that a failed local deployment restores code and preserves live writes."""

import os
from pathlib import Path
import sqlite3
import subprocess
import tarfile
import tempfile


deploy = Path(__file__).resolve().parent / "deploy" / "canli-guncelle.sh"
with tempfile.TemporaryDirectory(prefix="karfiyat-deploy-") as tmp:
    workspace = Path(tmp)
    live = workspace / "live"
    candidate = workspace / "candidate"
    binaries = workspace / "bin"
    binaries.mkdir()
    backups = workspace / "backups"
    for root in (live, candidate):
        for directory in ("includes", "public_html", "scripts"):
            (root / directory).mkdir(parents=True, exist_ok=True)
        (root / "includes/config.php").write_text(
            "<?php if (!defined('DB_PATH')) define('DB_PATH', __DIR__.'/../data/app.sqlite');"
        )
        (root / "includes/functions.php").write_text(
            "<?php require __DIR__.'/config.php'; function db() { return new PDO('sqlite:'.DB_PATH); }"
        )
        (root / "public_html/index.php").write_text(f"<?php echo '{root.name}';")
    (candidate / "public_html/new-page.php").write_text("<?php echo 'new page';")
    database = live / "data/app.sqlite"
    database.parent.mkdir()
    key = live / "data/.enc-key"
    key.write_text("original-test-key")
    with sqlite3.connect(database) as connection:
        connection.execute("CREATE TABLE users (id INTEGER PRIMARY KEY)")
        connection.execute("INSERT INTO users VALUES (1)")

    archive = workspace / "release.tar.gz"
    with tarfile.open(archive, "w:gz") as package:
        for directory in ("includes", "public_html", "scripts"):
            package.add(candidate / directory, arcname=directory)

    curl = binaries / "curl"
    curl.write_text("""#!/usr/bin/env python3
import os
from pathlib import Path
import sqlite3

live = Path(os.environ["KARFIYAT_ROOT"])
runtime_file = live / "public_html/runtime.txt"
if not runtime_file.exists():
    with sqlite3.connect(live / "data/app.sqlite") as connection:
        connection.execute("INSERT INTO users VALUES (2)")
    (live / "data/.enc-key").write_text("updated-test-key")
    runtime_file.write_text("created during deployment")
print("503", end="")
""")
    curl.chmod(0o700)

    result = subprocess.run(
        ["bash", str(deploy), "yayinla", str(archive)],
        env={
            **os.environ,
            "PATH": str(binaries) + os.pathsep + os.environ["PATH"],
            "KARFIYAT_ROOT": str(live),
            "KARFIYAT_BACKUPS": str(backups),
            "KARFIYAT_URL": "https://fixture.invalid",
        },
        capture_output=True, text=True, timeout=30,
    )
    assert result.returncode == 2, result.stdout + result.stderr
    assert (live / "public_html/index.php").read_text() == "<?php echo 'live';"
    assert not (live / "public_html/new-page.php").exists()
    assert (live / "public_html/runtime.txt").read_text() == "created during deployment"
    assert key.read_text() == "updated-test-key"
    with sqlite3.connect(database) as connection:
        assert connection.execute("SELECT id FROM users ORDER BY id").fetchall() == [(1,), (2,)]
    backup, = backups.iterdir()
    assert (backup / ".enc-key").read_text() == "original-test-key"
    with sqlite3.connect(backup / "app.sqlite") as connection:
        assert connection.execute("SELECT id FROM users").fetchall() == [(1,)]
    print("PASS deploy rollback restores code and preserves subsequent database and key writes")
