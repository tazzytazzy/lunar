# 0077 - Provider-free order finalization

- Status: accepted
- Author: TrueLost Commerce
- Created: 2026-09-19
- TODO item: Provider-free capture recording and order placement

## Problem

Lunar's existing payment convenience actions combine provider transport with
local order-ledger mutation. Applications that already own provider selection,
idempotency, reconciliation, and authoritative payment outcomes need a safe way
to record those outcomes without asking Lunar to contact a provider again.

Order placement also dispatches `OrderPlaced` synchronously from an observer.
That does not provide a durable, restart-discoverable claim when placement must
commit atomically with an already-authoritative capture.

## Proposal

Add two focused public actions:

- `FinalizeOrderCapture` records one already-authoritative successful capture,
  recomputes payment status, and supports exact replay through a caller identity
  and versioned SHA-256 fingerprint.
- `FinalizeOrderPlacement` atomically records an optional exact-total capture,
  resolves payment status, places one draft order, and creates one stable
  `OrderPlaced` claim.

Both actions accept immutable request data objects, resolve and lock the order
by public ID, perform no provider I/O, and return immutable scalar result data
objects. Reusing an identity with the same fingerprint is a replay; reusing it
with different inputs fails before mutation. Caller identities are printable
ASCII and scoped to an order and transition kind.

The flat v2 baseline migrations store the capture and placement replay fields.
The orders baseline owns the nullable placement transaction column and index;
the transactions baseline adds its foreign key after the transactions table is
created. Transaction amounts use an unsigned big integer, while the actions
continue to reject values outside the non-negative PHP integer range.

Placement writes quietly so the existing order observer does not publish the
event inside the transaction. After commit, a scalar dispatcher refetches and
locks the order, verifies the pending claim, synchronously dispatches
`OrderPlaced`, then records completion. A scheduled command retries pending
claims after process loss. Duplicate publication carries the same stable claim
identity so listeners can remain idempotent.

Existing payment types and convenience actions remain unchanged. The finalizer
accepts any non-empty compatibility driver and reference; provider selection
and provider transport stay outside this boundary.

## Alternatives considered

- Reusing `CaptureOrder` or `CreateOrder` was rejected because those convenience
  paths retain provider-oriented behavior and do not expose the required replay
  boundary.
- A generic order-finalizations or outbox table was rejected because the order
  and transaction rows already provide the narrow ownership and locking model.
- Dispatching from the observer was rejected for this path because it can run
  before the complete placement boundary commits and cannot be rediscovered
  after process loss.

## Migration impact

- Fold the replay, claim, transaction-link, and precision-six placement timestamp
  fields into the existing v2 alpha orders and transactions baseline migrations.
- Add explicitly named short indexes and the cross-baseline foreign key.
- Add two action contracts, one non-action dispatcher contract, four immutable
  data objects, and their concrete implementations.
- No v1 upgrade rule, compatibility migration, provider driver, locale change,
  Filament change, or admin change is required.

## Open questions

None. The accepted implementation contract fixes the DTO fields, replay tuples,
lock order, transaction boundaries, event identity, and recovery behavior.

## References

- TrueLost Commerce Story 3.1b, provider-free Lunar placement and capture finalizers
- Lunar specs 0022, 0025, 0029, 0030, 0031, 0032, and 0070

## Implementation plan

- [ ] Slice 1 - Add capture DTOs, fingerprinting, persistence, action contract,
  implementation, binding, and focused tests.
- [ ] Slice 2 - Add placement DTOs, atomic placement, claim dispatch/recovery,
  schema, event identity, scheduling, and focused tests.
