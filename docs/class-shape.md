# The class-shape gate

Two questions about every class the framework ships, answered from the syntax tree and enforced as a gate.

`composer class-shape` runs `tools/ci/assert-substitutability-and-immutability.php`. It is part of `composer qa` and of CI.

## The two questions

**Can a consumer substitute what the framework depends on?** A dependency typed as a `final` concrete class can be neither implemented nor extended, so no decorator, spy or tenant-scoped variant is possible. A non-final concrete class can only be decorated by inheritance, which ties the decorator to the internals of what it wraps. Only an interface leaves the seam open. Value objects, enums and exceptions carry data rather than behaviour, so there is nothing to substitute; they are recognised by their structure, never by their name.

**Which form of immutability could each property take?** Every property gets one verdict. `readonly` is stronger than `private(set)`, so a property written only during construction is reported as one that should be `readonly`, even when it already carries `private(set)`.

Both answers depend on statements elsewhere in the tree, such as a write from another class, so the gate reads the syntax tree with nikic/php-parser and always indexes the whole tree.

## What PHP allows

The verdicts rest on these rules of PHP 8.6:

| Rule                                                                      | What PHP does               |
| ------------------------------------------------------------------------- | --------------------------- |
| `readonly` without a declared type                                        | Compile error               |
| `readonly` on a static property                                           | Compile error               |
| `readonly` on a property with a default value                             | Allowed, the default is set |
| Writing such a property again in the constructor                          | Error                       |
| `readonly` on a hooked property, `get` or `set`                           | Compile error               |
| Indirect modification of a `readonly` property (`$this->items[] = $item`) | Error, even while building  |
| Initialising a `readonly` property from a static factory of the class     | Allowed                     |
| Initialising it again inside `__clone()`                                  | Allowed                     |
| Initialising it inside `__unserialize()`                                  | Allowed, nothing is set yet |
| Changing it with clone-with, from inside the class                        | Allowed                     |
| Changing it with clone-with, from outside                                 | Error                       |
| Asymmetric visibility without a declared type                             | Compile error               |
| Asymmetric visibility on a static property                                | Allowed, and enforced       |
| A subclass writing a `private(set)` property                              | Error                       |
| A subclass writing a `protected(set)` property                            | Allowed                     |
| Writing a hooked property that has no backing store                       | Error, even while building  |

A property that an interface requires with `set` cannot be `readonly`: no implementation satisfies both. An interface property declares no storage, so it is not counted.

## Running it

| Command                                          | What it does                                               |
| ------------------------------------------------ | ---------------------------------------------------------- |
| `composer class-shape`                           | The gate, as CI runs it                                    |
| `composer class-shape -- src/Routing/Router.php` | Reports on one path; the index still covers the whole tree |
| `composer class-shape -- --question=2 --json`    | One question, as JSON                                      |
| `composer class-shape -- --strict`               | Every concrete dependency, not only the `final` ones       |
| `composer class-shape:baseline`                  | Writes the accepted findings of the default run            |

`--index=` narrows the index too, and `--baseline=` names another baseline than `tools/php/substitutability-baseline.json`. Exit codes: `0` when nothing is new, `1` on a finding or a stale baseline entry, `2` when the gate could not judge.

[ADR-0068](adr/0068-a-baseline-records-what-was-measured.md) says how a baseline entry names its finding, and which entries the gate refuses.
