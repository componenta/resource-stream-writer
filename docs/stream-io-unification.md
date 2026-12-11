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
