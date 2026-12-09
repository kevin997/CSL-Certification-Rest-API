"""Disposable SQLite invariant rehearsal; never import into application code."""
import concurrent.futures
import re
import sqlite3
import tempfile
import threading
import unittest
from contextlib import closing
from pathlib import Path

SCHEMA = """
CREATE TABLE spaces (
    id INTEGER PRIMARY KEY,
    revision INTEGER NOT NULL DEFAULT 0
);
CREATE TABLE hosts (
    hostname TEXT PRIMARY KEY NOT NULL,
    space_id INTEGER NOT NULL REFERENCES spaces(id),
    state TEXT NOT NULL CHECK (state IN ('pending', 'primary', 'alias')),
    generation INTEGER NOT NULL DEFAULT 1,
    expires_at INTEGER,
    verified_generation INTEGER,
    attachment_ready INTEGER NOT NULL DEFAULT 0
);
CREATE UNIQUE INDEX one_primary ON hosts(space_id) WHERE state = 'primary';
CREATE VIEW public_hosts AS SELECT hostname, space_id FROM hosts
    WHERE state IN ('primary', 'alias');
"""


def canonical_hostname(raw):
    # Fixture contract: ASCII DNS only. Production normalization and policies
    # for reserved/managed hostnames belong to the API, not this rehearsal.
    host = raw.strip().removesuffix(".").lower()
    if not raw.isascii() or len(host) > 253 or not re.fullmatch(
        r"(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}", host
    ):
        raise ValueError("Not an ASCII hostname")
    return host


class Rejected(Exception):
    pass


class ClaimsTest(unittest.TestCase):
    def setUp(self):
        directory = tempfile.TemporaryDirectory()
        self.addCleanup(directory.cleanup)
        self.db = Path(directory.name, "fixture.db")
        with closing(self.connect()) as db, db:
            db.executescript(SCHEMA)
            db.executemany("INSERT INTO spaces(id) VALUES (?)", [(1,), (2,)])
            db.executemany("INSERT INTO hosts(hostname, space_id, state) VALUES (?, ?, ?)", [
                ("old.school.org", 1, "primary"), ("alias.school.org", 1, "alias"),
                ("other.school.org", 2, "primary"),
            ])

    def connect(self):
        db = sqlite3.connect(self.db, timeout=5)
        db.execute("PRAGMA foreign_keys=ON")
        return db

    def stage(self, space, raw):
        with closing(self.connect()) as db, db:
            db.execute(
                "INSERT INTO hosts(hostname, space_id, state, expires_at) VALUES (?, ?, 'pending', 120)",
                (canonical_hostname(raw), space),
            )

    def verify(self, space, hostname, generation, now):
        # Only a trusted DNS verifier may make this transition in production.
        with closing(self.connect()) as db, db:
            return db.execute(
                """UPDATE hosts SET verified_generation=generation
                   WHERE space_id=? AND hostname=? AND state='pending'
                     AND generation=? AND expires_at>?""",
                (space, hostname, generation, now),
            ).rowcount == 1

    def promote(self, space, hostname, generation, revision, old_primary, now):
        with closing(self.connect()) as db, db:
            db.execute("BEGIN IMMEDIATE")
            if db.execute(
                "UPDATE spaces SET revision=revision+1 WHERE id=? AND revision=?", (space, revision)
            ).rowcount != 1:
                raise Rejected("Stale space revision")
            if db.execute(
                "UPDATE hosts SET state='alias' WHERE space_id=? AND hostname=? AND state='primary'",
                (space, old_primary),
            ).rowcount != 1:
                raise Rejected("Stale primary address")
            if db.execute(
                """UPDATE hosts SET state='primary'
                   WHERE space_id=? AND hostname=? AND state='pending'
                     AND generation=? AND verified_generation=generation
                     AND expires_at>? AND attachment_ready=1""",
                (space, hostname, generation, now),
            ).rowcount != 1:
                raise Rejected("Claim is not ready")

    def mark_attached(self):
        with closing(self.connect()) as db, db:
            db.execute("UPDATE hosts SET attachment_ready=1 WHERE hostname='new.school.org'")

    def snapshot(self):
        with closing(self.connect()) as db:
            return dict(db.execute("SELECT hostname, space_id FROM public_hosts"))

    def test_parallel_claims_have_one_owner(self):
        barrier = threading.Barrier(2)

        def claim(space, host):
            barrier.wait(timeout=5)
            try:
                self.stage(space, host)
            except sqlite3.IntegrityError as failure:
                self.assertEqual(sqlite3.SQLITE_CONSTRAINT_PRIMARYKEY, failure.sqlite_errorcode)
                return None
            return space

        with concurrent.futures.ThreadPoolExecutor(max_workers=2) as pool:
            a = pool.submit(claim, 1, "New.School.Org.")
            b = pool.submit(claim, 2, "new.school.org")
            winners = [owner for owner in (a.result(), b.result()) if owner]
        self.assertEqual(1, len(winners))
        with closing(self.connect()) as db:
            self.assertEqual([(winners[0],)], db.execute(
                "SELECT space_id FROM hosts WHERE hostname='new.school.org'"
            ).fetchall())
        self.assertNotIn("new.school.org", self.snapshot())

    def test_existing_primary_and_alias_use_same_namespace(self):
        for hostname in ("old.school.org", "alias.school.org"):
            with self.assertRaises(sqlite3.IntegrityError):
                self.stage(2, hostname)

    def test_bad_promotion_rolls_back_demotion_and_revision(self):
        self.stage(1, "new.school.org")
        before = self.snapshot()
        self.mark_attached()
        with self.assertRaises(Rejected):
            self.promote(1, "new.school.org", 1, 0, "old.school.org", 100)
        self.assertFalse(self.verify(2, "new.school.org", 1, 100))
        self.assertTrue(self.verify(1, "new.school.org", 1, 100))
        for generation, revision, old, now in [
            (1, 9, "old.school.org", 100), (1, 0, "wrong.school.org", 100),
            (2, 0, "old.school.org", 100), (1, 0, "old.school.org", 120),
        ]:
            with self.assertRaises(Rejected):
                self.promote(1, "new.school.org", generation, revision, old, now)
            self.assertEqual(before, self.snapshot())
        self.promote(1, "new.school.org", 1, 0, "old.school.org", 101)

    def test_restaged_proof_cannot_promote_and_old_address_keeps_working(self):
        self.stage(1, "new.school.org")
        self.assertTrue(self.verify(1, "new.school.org", 1, 100))
        with self.assertRaises(Rejected):
            self.promote(1, "new.school.org", 1, 0, "old.school.org", 100)
        with closing(self.connect()) as db, db:
            db.execute("UPDATE hosts SET generation=2, expires_at=180, verified_generation=NULL "
                       "WHERE space_id=1 AND hostname='new.school.org'")
        self.mark_attached()
        self.assertFalse(self.verify(1, "new.school.org", 1, 110))
        with self.assertRaises(Rejected):
            self.promote(1, "new.school.org", 1, 0, "old.school.org", 110)
        self.assertTrue(self.verify(1, "new.school.org", 2, 110))
        self.promote(1, "new.school.org", 2, 0, "old.school.org", 111)
        self.assertEqual({"old.school.org": 1, "alias.school.org": 1,
                          "new.school.org": 1, "other.school.org": 2}, self.snapshot())
        with closing(self.connect()) as db:
            self.assertEqual([("alias",), ("primary",)], db.execute(
                "SELECT state FROM hosts WHERE hostname IN ('old.school.org', 'new.school.org') "
                "ORDER BY state"
            ).fetchall())


if __name__ == "__main__":
    unittest.main()
