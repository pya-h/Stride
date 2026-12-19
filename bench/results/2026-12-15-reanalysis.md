# 2026-12-15 real-HTTP benchmark reanalysis

**Status:** corrected descriptive summary of the checked-in capture. The raw
requests are real measurements, but the original headline estimator selected
the highest of three sweep medians. That selection favors high results and is
not a neutral estimate. This reanalysis keeps the raw capture intact and uses
the median of the three per-sweep medians.

## Capture and calculation

The checked-in capture contains 120 scenario files: five apps × eight
scenarios × three sweeps. Each file has five `wrk` runs, for 600 throughput
samples total. I recalculated the values from the individual `Requests/sec:`
lines and cross-checked them against the per-sweep medians in the original
`summary.json`.

Each sweep median is the median of five 2-second `wrk` runs. The center shown
below is the median of those three sweep medians. The range is the lowest to
highest sweep median. With only three sweep blocks, that range is descriptive
spread; it is not a confidence interval. Desktop and thermal interference can
raise or lower individual results, so selecting the maximum cannot be justified
as a way to remove noise.

Environment recorded by the capture: Intel i7-4720HQ, 8 logical cores,
PHP 8.4.28 FPM, nginx 1.30.6, `wrk` 4.1.0, 8 static FPM workers, opcache on,
JIT off, 4 wrk threads, 50 connections, 2 seconds warmup on S0. The suite used
SQLite with 1,000 seeded rows and local loopback HTTP. It is not a network
database or production deployment comparison.

The captured source was recorded as
`0722722c37f05b62888df1ed9cb9537ee256ac29+dirty`; that commit object is not in
the current checkout, so this exact source state cannot be rebuilt from the
repository. Raw output and the original JSON remain under
[`2026-12-15-real/`](2026-12-15-real/). The original summary retains the former
best-of-three aggregate; its per-sweep values are the input to this corrected
calculation.

## Corrected median throughput

Requests per second, rounded to the nearest whole request:

| Scenario | Stride | Plain PHP | Slim 4 | Symfony 8.2 | Laravel 12 |
|---|---:|---:|---:|---:|---:|
| S0 health | 8,220 | 11,132 | 5,249 | 2,507 | 1,630 |
| S1 JSON route | 8,100 | 11,066 | 5,101 | 2,381 | 1,598 |
| S2 valid POST | 7,918 | 10,706 | 5,004 | 2,366 | 1,563 |
| S2i invalid POST | 7,737 | 10,635 | 5,058 | 2,358 | 1,505 |
| S3 response/middleware semantics* | 8,354 | 10,925 | 5,266 | 2,603 | 1,531 |
| S4 one DB query | 6,680 | 7,289 | 4,199 | 2,225 | 1,406 |
| S5 ten DB queries | 4,852 | 7,009 | 3,732 | 2,139 | 1,334 |
| S6 DB write/transaction | 179 | 187 | 153 | 147 | 157 |

## Sweep ranges

Each cell is the observed low–high range of the three per-sweep medians, in
requests per second. Wide ranges show that the center should be treated as
exploratory. They do not identify the cause of the variation.

| Scenario | Stride | Plain PHP | Slim 4 | Symfony 8.2 | Laravel 12 |
|---|---:|---:|---:|---:|---:|
| S0 | 7,436–8,669 | 10,667–11,157 | 4,991–5,538 | 2,199–2,809 | 1,324–1,672 |
| S1 | 7,442–8,487 | 10,587–11,168 | 4,970–5,369 | 2,145–2,666 | 1,282–1,619 |
| S2 | 6,639–8,058 | 9,609–10,963 | 4,885–5,222 | 2,007–2,652 | 1,413–1,570 |
| S2i | 6,595–7,863 | 9,066–10,642 | 4,918–5,223 | 1,977–2,644 | 1,493–1,578 |
| S3 | 7,192–8,416 | 9,026–11,032 | 5,214–5,322 | 2,145–2,703 | 1,368–1,592 |
| S4 | 6,278–6,726 | 7,153–8,641 | 3,536–4,217 | 1,791–2,310 | 1,259–1,454 |
| S5 | 4,547–4,955 | 6,842–7,617 | 3,151–3,765 | 1,714–2,205 | 1,232–1,394 |
| S6 | 175–179 | 172–190 | 153–165 | 143–164 | 139–161 |

## What the capture supports

- On S0, Stride's corrected center is 8,220 req/s, about 73.8% of plain PHP,
  1.57× Slim, 3.28× Symfony and 5.04× Laravel in these fixtures.
- Stride is about 91.6% of plain PHP on S4 and 69.2% on S5. The S5 difference
  deserves profiling, but the fixture does not isolate one database abstraction
  cost.
- The claim that Stride prepares every S5 statement on every call was wrong.
  `PdoDatabase` caches prepared statements by SQL with a 64-SQL upper bound and
  closes cursors. The fixture makes repeated `Database` calls and bindings;
  comparison fixtures keep a statement and use `execute(array)` in their loop.
- S3 is not a like-for-like middleware cost test. Plain PHP adds four headers
  inline; Symfony uses three response listeners and sets the fourth header in
  the controller; the other fixtures use middleware stacks. Read this as a
  response-semantics check only.
- S6 sits around 147–187 req/s for the corrected centers. SQLite's serialized
  writes and commits dominate this workload.
- Worker-mode loopback numbers are separate, single-client observations. A
  single keep-alive connection is handled by one worker, so those results do
  not establish multiworker scaling or server capacity. Summed `VmRSS` also
  counts shared pages repeatedly; use PSS or cgroup memory for better future
  memory comparisons.

## Historical report status

The original generated reports
([`report.md`](2026-12-15-real/report.md) and
[`2026-12-15-real-bench.md`](2026-12-15-real-bench.md)) show the maximum of
three sweep medians and must not be used for headline comparisons. They are
retained as an audit trail; the tables in this reanalysis supersede them. A
fresh benchmark run using the corrected harness is required for a repeatable
release or framework comparison.
