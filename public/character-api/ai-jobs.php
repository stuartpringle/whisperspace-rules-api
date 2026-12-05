<?php

declare(strict_types=1);

// Shared queue mechanics for AI jobs run by the host worker (scripts/npc-image-worker.mjs):
// NPC images (npc-image-jobs.php) and NPC stat blocks (npc-generate-jobs.php). Each job type
// has its own table with these columns: id, status (queued|running|done|failed), attempts,
// error, not_before, claimed_at, finished_at, created_at, updated_at.
//
// The worker authenticates with WS_NPC_IMAGE_WORKER_KEY. Table names passed in here are
// constants from the job files, never request input.

const AI_JOB_MAX_ATTEMPTS = 3;
// A claimed job not reported back within this time is assumed lost.
const AI_JOB_STALE_SECONDS = 15 * 60;
// Plan-limit deferrals stop once a job is this old.
const AI_JOB_GIVE_UP_SECONDS = 24 * 3600;

function has_valid_ai_worker_key(): bool {
  $expected = trim((string)(getenv("WS_NPC_IMAGE_WORKER_KEY") ?: ""));
  if ($expected === "") return false;
  $provided = get_provided_api_key();
  return $provided !== "" && hash_equals($expected, $provided);
}

function ai_job_fetch(PDO $pdo, string $table, string $id): ?array {
  $stmt = $pdo->prepare("SELECT * FROM {$table} WHERE id = :id");
  $stmt->execute([":id" => $id]);
  $row = $stmt->fetch(PDO::FETCH_ASSOC);
  return $row ?: null;
}

function ai_job_update(PDO $pdo, string $table, string $id, array $fields): void {
  $fields["updated_at"] = gmdate("c");
  $sets = [];
  $params = [":id" => $id];
  foreach ($fields as $column => $value) {
    $sets[] = "{$column} = :{$column}";
    $params[":{$column}"] = $value;
  }
  $pdo->prepare("UPDATE {$table} SET " . implode(", ", $sets) . " WHERE id = :id")->execute($params);
}

function ai_job_insert(PDO $pdo, string $table, array $job): void {
  $columns = array_keys($job);
  $pdo->prepare("INSERT INTO {$table} (" . implode(", ", $columns) . ") VALUES (:" . implode(", :", $columns) . ")")
    ->execute(array_combine(array_map(fn($c) => ":{$c}", $columns), array_values($job)));
}

/** Common columns of a new queued job. */
function ai_job_new(array $fields): array {
  $now = gmdate("c");
  return array_merge([
    "id" => uuid4(),
    "status" => "queued",
    "attempts" => 0,
    "error" => null,
    "not_before" => $now,
    "claimed_at" => null,
    "finished_at" => null,
    "created_at" => $now,
    "updated_at" => $now,
  ], $fields);
}

function ai_job_finish(PDO $pdo, string $table, string $id, string $status, ?string $error, array $extra = []): void {
  ai_job_update($pdo, $table, $id, array_merge(["status" => $status, "error" => $error, "finished_at" => gmdate("c")], $extra));
}

function ai_job_retry_or_fail(PDO $pdo, string $table, array $job, string $error): void {
  if ((int)$job["attempts"] >= AI_JOB_MAX_ATTEMPTS) {
    ai_job_finish($pdo, $table, $job["id"], "failed", $error);
    return;
  }
  ai_job_update($pdo, $table, $job["id"], [
    "status" => "queued",
    "error" => $error,
    "not_before" => gmdate("c", time() + 60),
    "claimed_at" => null,
  ]);
}

/** Return lost jobs to the queue, or fail them once they are out of attempts. */
function ai_jobs_recover_stale(PDO $pdo, string $table, string $error): void {
  $cutoff = gmdate("c", time() - AI_JOB_STALE_SECONDS);
  $stmt = $pdo->prepare("SELECT * FROM {$table} WHERE status = 'running' AND claimed_at < :cutoff");
  $stmt->execute([":cutoff" => $cutoff]);
  foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $job) {
    ai_job_retry_or_fail($pdo, $table, $job, $error);
  }
}

/** Claims the oldest due job (marking it running), or null. */
function ai_job_claim_next(PDO $pdo, string $table, string $staleError): ?array {
  ai_jobs_recover_stale($pdo, $table, $staleError);
  $stmt = $pdo->prepare("SELECT * FROM {$table} WHERE status = 'queued' AND not_before <= :now ORDER BY created_at ASC LIMIT 5");
  $stmt->execute([":now" => gmdate("c")]);
  foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $job) {
    $now = gmdate("c");
    $claim = $pdo->prepare("UPDATE {$table} SET status = 'running', attempts = attempts + 1, claimed_at = :claimed, updated_at = :updated WHERE id = :id AND status = 'queued'");
    $claim->execute([":claimed" => $now, ":updated" => $now, ":id" => $job["id"]]);
    if ($claim->rowCount() === 1) return ai_job_fetch($pdo, $table, $job["id"]);
  }
  return null;
}

function ai_job_require_running(PDO $pdo, string $table, string $id): array {
  $job = ai_job_fetch($pdo, $table, $id);
  if (!$job) respond_error(404, "not_found");
  if ($job["status"] !== "running") respond_error(409, "job_not_running", ["status" => $job["status"]]);
  return $job;
}

/**
 * POST <jobs>/:id/fail  { error, deferSeconds? }: a plan or rate limit (deferSeconds) waits
 * without spending an attempt; other failures are retried until the attempts run out.
 * Responds with the job's new status.
 */
function ai_job_worker_fail(PDO $pdo, string $table, array $job, string $defaultError): void {
  $body = parse_body();
  $error = mb_substr(trim((string)($body["error"] ?? "")) ?: $defaultError, 0, 500);
  $defer = (int)($body["deferSeconds"] ?? 0);
  if ($defer > 0) {
    if (time() - (int)strtotime($job["created_at"]) > AI_JOB_GIVE_UP_SECONDS) {
      ai_job_finish($pdo, $table, $job["id"], "failed", $error);
    } else {
      ai_job_update($pdo, $table, $job["id"], [
        "status" => "queued",
        "error" => $error,
        "attempts" => max(0, (int)$job["attempts"] - 1),
        "not_before" => gmdate("c", time() + min($defer, 6 * 3600)),
        "claimed_at" => null,
      ]);
    }
  } else {
    ai_job_retry_or_fail($pdo, $table, $job, $error);
  }
  $after = ai_job_fetch($pdo, $table, $job["id"]);
  respond(200, ["ok" => true, "status" => $after["status"] ?? null]);
}
