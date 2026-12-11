# Stream I/O unification — write phase

Baseline: `8f14fc68e1b2a69daf9f4f69fd2c399996ea6282`; [native writer CI](https://github.com/componenta/resource-stream-writer/actions/runs/48196262729) passed. PSR-7 writer baseline `9c560ecc360329644c3fa2de5bfa07e9ab82978b`; [CI](https://github.com/componenta/stream-writer/actions/runs/48196603705) passed.

## Ownership and acceptance

The PHP-only native writer package owns the shared transport-independent write loop (`StreamWriteOperations`) so the PSR-7 writer can depend on it without introducing a PSR dependency into native consumers. This is a candidate for the next additive minor dependency line (1.1); no release is authorized. The native and PSR-7 façades remain separate transport boundaries. The native metadata and warning scope, direct native fast path, producer exception identity, caller ownership, zero-progress failure, bounded requests, total byte limit and partial-progress behavior are retained. The generic loop does not manage resources or catch transport/producer errors.

The existing public write/writeChunks contracts and their current tests are the verification seams. No private-method tests or new implementation-specific seam is added. This is a behavior-preserving refactoring, not a manufactured RED/GREEN bug cycle. Preserve the existing coverage and mutation gates. The cross-package consumer must verify the exact candidate source and exercise existing tests on PHP 8.4/8.5, Linux and Windows; paired benchmarks are required before accepting performance. FileWriter must be tested with the same native candidate. Reader/positioning unification is a separate follow-up. No main merge or publication.

## Open work

- [ ] PSR-7 consumer delegates both loops and verifies exact dependency.
- [ ] Native and PSR-7 test, analysis, coverage, mutation and benchmark results.
- [ ] FileWriter integration with the candidate.
- [ ] Reader and extent consolidation with shared native/PSR boundary tests.
- [ ] Consumer integration graph and performance acceptance.

## Performance follow-up

[Paired integration benchmarks](https://github.com/componenta/file-writer/actions/runs/48875968089) passed all correctness checks but exposed unacceptable dispatch overhead. On PHP 8.4 / 8.5 with OPcache enabled, native 64-byte writes took +20.3% / +23.8%; chunk writes +53.7% / +64.8%; PSR chunk writes +101.6% / +121.4%. Large native writes were +12.1% / +6.1%. Keep a single source implementation but compose the shared loops as a generic trait, eliminating per-operation callback creation, invocation and the extra accepted-count helper. Both adapters retain their original error types and native warning scope. A direct native request is still offered the original complete string before falling back to bounded adaptive requests. No user-facing writer contract or test expectation changes; no new tests at private seams. Re-run the original native/PSR gates and exact paired integration benchmarks. The prior graph remains the measured baseline for this optimization; no new speed claim until measured.

## Reuse measured chunk lengths

The [block-optimized integration](https://github.com/componenta/file-writer/actions/runs/48881277851) passed all four jobs. Paired OPcache-on writer latency remained +12.1% / +16.6% for native chunk writes and +21.9% / +18.5% for PSR chunk writes on PHP 8.4 / 8.5. Large writes remained near the original throughput.

The shared sequence now passes the exact already measured chunk length into the single adaptive write loop. The loop offers the original string whenever the complete first request fits, derives the length of subsequent bounded substrings from the known remaining byte count, and returns immediately after complete progress. The native warning scope remains around each chunk, never around producer advancement. The PSR consumer can alias the shared write method directly rather than forward through an extra wrapper. No old implementation is retained.

Isolated PHP 8.4.24 preflight with OPcache enabled compared the previous loop and this proposed loop over 336 combinations of input lengths, direct/bounded requests and scripted progress/failures. All request sequences, accepted bytes and outcomes matched. A second isolated benchmark using a real memory resource and a synthetic full-write adapter (not the full transport packages) measured 32-chunk sequences: native 64-byte -21.1%, native 4096-byte -12.6%, synthetic adapter 64-byte -11.4%, synthetic adapter 4096-byte -12.4%. This microbenchmark omits native warning scope and uses the direct alias for the synthetic/native harness, so the results must not be interpreted as measured package speedups. Single-write and large-write results were mixed (up to +3.7% in that experiment). Existing public tests and thresholds are unchanged. Require exact full-package CI and paired original-source benchmarks before accepting performance. No release authorized.

## Partial-write dispatch follow-up

The [known-length integration](https://github.com/componenta/file-writer/actions/runs/48883474953) passed all four jobs and reduced OPcache-on native/PSR chunk latency to +4.4%/+1.7% (PHP 8.4) and +2.7%/-0.3% (PHP 8.5), compared with the original source baseline. PSR repeated short writes remained +26.5%/+23.9%. An isolated local PHP 8.4.24 experiment with seven alternating samples compared equivalent loops using a real memory-backed synthetic transport with controlled short acceptance. All 672 input-length/request/invalid-progress combinations matched request sequences, bytes and error outcomes. The lazy first-class callable variant reduced the measured partial-31 and partial-1024 cases by 15.1% and 14.4% against the previous loop; full 64-byte writes were +4.5%, full 4 KiB -0.1%, full 128 KiB approximately unchanged. These are isolated loop results, not full-package performance evidence.

The shared loop now binds a raw transport callable only after a positive partial write that leaves bytes outstanding. Native returns false and retains its per-call open-resource check. Expected write exception translation is centralized around the transport call, outside progress validation, preserving the original cause and unrelated exceptions. There is still one adaptive loop. The concrete implementation includes the native opt-out and Throwable mapping, so the exact full-package performance must be remeasured; the synthetic prototype did not measure those additional details. No public API change, new test seam, changed assertions or quality gate. No release authorized.

The first [partial-dispatch native run](https://github.com/componenta/resource-stream-writer/actions/runs/48885990080) passed its 20 tests / 61 assertions but PHPStan correctly required the native opt-out return type to reflect its unconditional false result. Narrow the concrete method to false (covariant with the shared hook). No runtime behavior, shared algorithm, tests or gates changed. Reverify and refresh exact pins.
