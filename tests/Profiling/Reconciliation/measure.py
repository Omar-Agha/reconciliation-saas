"""Run one admitted synthetic fixture through the ordinary scheduler and Horizon."""
import argparse
import json
import os
from pathlib import Path
import shutil
import signal
import subprocess
import time

parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument("fixture", type=Path)
parser.add_argument("--dispatch-now", action="store_true", help="Run the normal due sweep immediately after service startup")
reciprocal = parser.add_mutually_exclusive_group()
reciprocal.add_argument("--exact-reciprocal", dest="reciprocal", action="store_const", const="join", help="Load the isolated exact-key join prototype")
reciprocal.add_argument("--batch-reciprocal", dest="reciprocal", action="store_const", const="batch", help="Load the isolated batch proof lookup prototype")
args = parser.parse_args()
fixture = json.loads(args.fixture.read_text())
run_id = int(fixture["run"])
size = int(fixture["size"])
root = Path.cwd()
storage = Path(os.environ["LARAVEL_STORAGE_PATH"]).resolve(strict=True)
output = Path(os.environ["AUDIT471_OUTPUT"]).resolve(strict=True)
database = os.environ["DB_DATABASE"]
if (
    not storage.parent.name.startswith("reconciliation-audit471.")
    or storage.parent.parent != Path("/private/tmp")
    or database not in {"reconciliation_audit471", "reconciliation_audit471_small"}
    or os.environ.get("DB_HOST") != "127.0.0.1"
    or os.environ.get("DB_PORT") != "54711"
    or os.environ.get("DB_URL")
    or os.environ.get("REDIS_HOST") != "127.0.0.1"
    or os.environ.get("REDIS_PORT") != "54712"
    or os.environ.get("REDIS_URL")
    or size not in {1000, 10000, 100000}
    or run_id < 1
):
    raise ValueError("Unexpected disposable target or fixture")

binding = subprocess.check_output([
    "docker", "inspect", "--format",
    '{{index .Config.Labels "reconciliation.audit"}} {{json .NetworkSettings.Ports}}',
    "reconciliation-audit471-pg", "reconciliation-audit471-redis",
], text=True).splitlines()
for line, port, internal_port in zip(binding, ["54711", "54712"], ["5432", "6379"]):
    label, _, ports = line.partition(" ")
    if label != "471" or json.loads(ports) != {
        internal_port + "/tcp": [{"HostIp": "127.0.0.1", "HostPort": port}]
    }:
        raise ValueError("Benchmark requires its own labelled database and broker containers")

runtime = storage / "runtime"
profiling = root / "tests/Profiling/Reconciliation"
if args.reciprocal:
    checkpoint = subprocess.check_output([
        "docker", "inspect", "--format", '{{index .Config.Labels "reconciliation.checkpoint"}}',
        "reconciliation-audit471-pg", "reconciliation-audit471-redis",
    ], text=True).splitlines()
    if checkpoint != ["472b1", "472b1"] or runtime.exists():
        raise ValueError("Prototype requires a fresh Phase 4.7.2B.1 runtime and services")

if not runtime.exists():
    runtime.mkdir()
    for entry in ["app", "config", "database", "resources", "routes", "vendor"]:
        (runtime / entry).symlink_to(root / entry, target_is_directory=True)
    shutil.copy(root / "artisan", runtime / "artisan")
    for entry in ["app.php", "providers.php"]:
        (runtime / "bootstrap").mkdir(exist_ok=True)
        shutil.copy(root / "bootstrap" / entry, runtime / "bootstrap" / entry)
    (runtime / "bootstrap" / "cache").mkdir()
    providers = runtime / "bootstrap" / "providers.php"
    setup = f"require {str(profiling / 'WorkerProbe.php')!r};\n"
    if args.reciprocal:
        prototype = runtime / "bootstrap" / "ProposalPage.php"
        with (root / "app/Modules/Reconciliation/Financial/ProposalPage.php").open("rb") as source, prototype.open("xb") as output_file:
            subprocess.run(["php", profiling / "reciprocal-lookup.php", args.reciprocal], stdin=source, stdout=output_file, check=True)
        setup += f"require {str(prototype)!r};\n"
    providers.write_text(providers.read_text().replace("return [", f"{setup}\nreturn [\n    WorkerProbe::class,"))
if (runtime / ".env").exists():
    raise ValueError("Unexpected .env in the disposable runtime")

# Read only, using the container's local socket.
def sql(query):
    return subprocess.check_output([
        "docker", "exec", "reconciliation-audit471-pg", "psql", "-XqAt",
        "-v", "ON_ERROR_STOP=1", "-U", "audit471", "-d", database, "-c", query,
    ], text=True).strip()


def tables():
    return json.loads(sql("""
        SELECT json_build_object(
            'database_bytes',pg_database_size(current_database()),
            'wal_lsn',pg_current_wal_insert_lsn(),
            'relations',(SELECT json_object_agg(relname, json_build_array(
                pg_relation_size(relid),pg_indexes_size(relid),pg_total_relation_size(relid)))
                FROM pg_stat_user_tables WHERE relname LIKE 'reconciliation_%' OR relname='audit_events')
        )
    """))


def state():
    return json.loads(sql(f"""
        SELECT to_jsonb(x) FROM (
            SELECT e.state, e.progress, e.claims, e.deliveries, e.failure, r.admitted_at,
                   r.completed_at, r.left_count, r.right_count,
                   r.accepted_count,r.withheld_count,r.reported_left,r.reported_right,r.organization_id
            FROM reconciliation_run_executions e JOIN reconciliation_runs r
                ON (r.organization_id,r.id)=(e.organization_id,e.run_id)
            WHERE e.run_id={run_id}
        ) x
    """))


def acceptance():
    return json.loads(sql(f"""
        SELECT json_build_object(
            'findings',(SELECT json_object_agg(side||':'||outcome||':'||coalesce(apply_disposition,'none'),v)
                FROM (SELECT f.side,f.outcome,f.apply_disposition,json_build_array(count(*),sum(i.amount_minor)::text,
                           sum(f.delta_minor)::text) v
                      FROM reconciliation_run_findings f JOIN reconciliation_run_records i
                          USING (organization_id,run_id,transaction_id)
                      WHERE f.run_id={run_id} GROUP BY 1,2,3) f),
            'matches',(SELECT count(*) FROM reconciliation_matches WHERE run_id={run_id}),
            'claims',(SELECT count(*) FROM reconciliation_match_participants WHERE run_id={run_id}),
            'revisions',(SELECT json_build_array(min(opened_revision),max(opened_revision),count(DISTINCT opened_revision))
                FROM reconciliation_matches WHERE run_id={run_id}),
            'wrong_pairs',(SELECT count(*) FROM reconciliation_matches m
                JOIN financial_transactions l ON (l.organization_id,l.id)=(m.organization_id,m.left_transaction_id)
                JOIN financial_transactions r ON (r.organization_id,r.id)=(m.organization_id,m.right_transaction_id)
                WHERE m.run_id={run_id} AND
                    (substring(l.stable_external_id from 2) <> substring(r.stable_external_id from 2)
                     OR l.amount_minor <> r.amount_minor OR l.currency_code <> r.currency_code OR l.currency_scale <> r.currency_scale)),
            'audits',(SELECT json_object_agg(action,n) FROM (
                SELECT action,count(*) n FROM audit_events WHERE organization_id={int(fixture["organization"])}
                AND ((action='reconciliation.match.accepted' AND metadata->>'run_id'='{run_id}') OR
                    (action='reconciliation.run.completed' AND target_id='{run_id}')) GROUP BY action) a)
        )
    """))


def verified(actual, final):
    shape = fixture.get("shape", "reference")
    reference = shape == "reference"
    accepted = size - size // 10 - size // 19 + size // 190 if reference else (0 if shape == "mixed-repeat" else 983)
    discrepancies = size - size // 10 - accepted if reference else 1
    findings = actual["findings"]
    assert final["left_count"] == final["reported_left"] == size, final
    assert final["right_count"] == final["reported_right"] == size, final
    assert final["accepted_count"] == accepted and final["withheld_count"] == 0, final
    assert actual["matches"] == accepted and actual["claims"] == 2 * accepted, actual
    assert actual["revisions"] == ([1, accepted, accepted] if accepted else [None, None, 0]) and actual["wrong_pairs"] == 0, actual
    audits = {"reconciliation.run.completed": 1}
    if accepted:
        audits["reconciliation.match.accepted"] = accepted
    assert actual["audits"] == audits, actual
    for side in ["left", "right"]:
        assert findings[f"{side}:unmatched:none"][0] == (size // 10 if reference else 2), actual
        if not reference:
            assert findings[f"{side}:ambiguous:none"][0] == (1 if side == "left" else 2), actual
            assert findings[f"{side}:search_incomplete:none"][0] == 12, actual
            if side == "left":
                assert findings["left:ineligible:none"][0] == 1, actual
            if shape == "mixed-repeat":
                assert findings[f"{side}:already_reconciled:none"][0] == 983, actual
        assert findings[f"{side}:discrepancy:none"][0] == discrepancies, actual
        assert sum(row[0] for key, row in findings.items() if key.startswith(side)) == size, actual
    assert findings["left:discrepancy:none"][2] == str(100 * discrepancies), actual
    assert findings["right:discrepancy:none"][2] is None, actual


tag = args.fixture.stem
summary_path = output / (tag + "-result.json")
if summary_path.exists() or state()["state"] != "pending":
    raise ValueError("Expected an unmeasured pending run")
summary = {"fixture": fixture, "before": tables()}
lock_samples = set()
command = ["php", "-d", "memory_limit=128M", "artisan"]
processes = []
with (output / (tag + "-horizon.log")).open("w") as horizon_log, (
    output / (tag + "-scheduler.log")
).open("w") as scheduler_log:
    try:
        for arguments, log in [
            (["horizon", "--environment=production"], horizon_log),
            (["schedule:work", "--no-interaction"], scheduler_log),
        ]:
            processes.append(subprocess.Popen(
                command + arguments, cwd=runtime, stdout=log,
                stderr=subprocess.STDOUT, start_new_session=True,
            ))
        summary["services_started"] = time.time()
        if args.dispatch_now:
            subprocess.run(command + ["reconciliation:dispatch-pending"], cwd=runtime, check=True, stdout=scheduler_log)
        deadline = time.monotonic() + 2400
        while time.monotonic() < deadline:
            if any(process.poll() is not None for process in processes):
                raise RuntimeError("An audit supervisor or scheduler exited")
            final = state()
            if final["state"] in {"failed", "completed", "blocked", "cancelled"}:
                break
            lock_samples.update(sql("""
                SELECT wait_event_type||':'||wait_event FROM pg_stat_activity
                WHERE datname=current_database() AND wait_event_type='Lock'
            """).splitlines())
            time.sleep(3)
        else:
            raise TimeoutError("Audit workload reached the 40-minute observation window")
        # Read physical growth and WAL before the acceptance query scans the relations.
        summary.update(final=final, after=tables(), sampled_lock_events=sorted(lock_samples))
        summary["wal_bytes"] = int(sql(
            "SELECT pg_wal_lsn_diff('" + summary["after"]["wal_lsn"] + "','" + summary["before"]["wal_lsn"] + "')"
        ))
        summary_path.write_text(json.dumps(summary, indent=2))
        if final["state"] != "completed":
            raise RuntimeError(f"Unsuccessful worker terminal state: {final}")
        summary["acceptance"] = acceptance()
        summary_path.write_text(json.dumps(summary, indent=2))
        verified(summary["acceptance"], final)
        summary["oracle_passed"] = True
        summary_path.write_text(json.dumps(summary, indent=2))
    finally:
        for process in reversed(processes):
            try:
                os.killpg(process.pid, signal.SIGTERM)
                process.wait(timeout=20)
            except ProcessLookupError:
                pass
            except subprocess.TimeoutExpired:
                os.killpg(process.pid, signal.SIGKILL)
                process.wait()
