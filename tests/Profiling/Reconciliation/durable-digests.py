"""Hash every durable financial row on either arm of a cloned synthetic benchmark."""
import argparse
import hashlib
import json
from pathlib import Path
import subprocess

parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument("database", choices=["reconciliation_audit471", "reconciliation_audit471_small"])
parser.add_argument("--storage", type=Path, required=True)
args = parser.parse_args()
container = "reconciliation-audit471-pg"
label = subprocess.check_output([
    "docker", "inspect", "--format", '{{index .Config.Labels "reconciliation.checkpoint"}}', container,
], text=True).strip()
if label not in {"472a", "472b1", "472b2", "472b3"}:
    raise ValueError("Expected a Phase 4.7.2 audit database container")
storage = args.storage.resolve(strict=True)
if storage.parent.parent != Path("/private/tmp") or not storage.parent.name.startswith("reconciliation-audit471."):
    raise ValueError("Expected private disposable benchmark storage")

psql = ["docker", "exec", container, "psql", "-XqAt", "-v", "ON_ERROR_STOP=1",
        "-U", "audit471", "-d", args.database, "-c"]
originals = json.loads(subprocess.check_output(psql + [
    "SELECT coalesce(json_agg(to_jsonb(evidence) ORDER BY id),'[]') FROM "
    "(SELECT id,storage_disk,object_key,file_size,file_sha256 FROM import_batches) AS evidence"
]))
private = (storage / "app/private/ingestion").resolve(strict=True)
for original in originals:
    path = (private / original["object_key"]).resolve(strict=True)
    if original["storage_disk"] != "ingestion" or not path.is_relative_to(private) or path.stat().st_size != original["file_size"]:
        raise ValueError("A synthetic original is missing or outside its isolated evidence disk")
    sha = hashlib.sha256()
    with path.open("rb") as evidence:
        for chunk in iter(lambda: evidence.read(2**16), b""):
            sha.update(chunk)
    if sha.hexdigest() != original["file_sha256"]:
        raise ValueError("A synthetic original digest differs from its captured evidence")

# Both arms clone one admitted database. Every generated identity and historical
# pointer can therefore compare directly. Only observed A/B wall timestamps differ.
relations = {
    "reconciliation_configurations": ("id", []),
    "reconciliation_configuration_versions": ("id", []),
    "reconciliation_purposes": ("organization_id, purpose_code", []),
    "reconciliation_runs": ("organization_id, id", ["completed_at"]),
    "reconciliation_run_executions": (
        "organization_id, run_id",
        ["available_at", "due_at", "claimed_at", "lease_until", "claims", "deliveries"],
    ),
    "reconciliation_run_records": ("organization_id, run_id, transaction_id", []),
    "reconciliation_run_findings": ("organization_id, run_id, transaction_id", ["applied_at"]),
    "reconciliation_matches": ("organization_id, run_id, left_transaction_id", ["decided_at"]),
    "reconciliation_match_participants": ("organization_id, match_id, side", []),
    "audit_events": ("id", ["created_at"]),
    "financial_transactions": ("id", []),
    "transaction_observations": ("id", []),
    "normalization_executions": ("id", []),
    "import_batches": ("id", []),
}
result = {}
for table, (ordering, omitted) in relations.items():
    mask = "" if not omitted else " - ARRAY[" + ",".join(f"'{name}'" for name in omitted) + "]"
    # COPY text renders escaped control characters, one canonical JSON value per physical line.
    sql = f"COPY (SELECT to_jsonb(t){mask} FROM {table} t ORDER BY {ordering}) TO STDOUT"
    sha = hashlib.sha256()
    rows = 0
    with subprocess.Popen(psql + [sql], stdout=subprocess.PIPE) as process:
        for line in process.stdout:
            sha.update(line)
            rows += 1
        if process.wait() != 0:
            raise RuntimeError(table)
    result[table] = {"rows": rows, "sha256": sha.hexdigest(), "omitted": omitted}
print(json.dumps({"verified_originals": len(originals), "relations": result}, indent=2))
