# DEPRECATED

This extension has been superseded by `extensions/observability/`.

Every class of `Pulsar\Extension\OpenTelemetry\*` has a counterpart under
`Pulsar\Extension\Observability\*`, renamed where the table says so:

| Old namespace                                             | New namespace                                             |
| --------------------------------------------------------- | --------------------------------------------------------- |
| `OpenTelemetry\Bridge\*`                                  | `Observability\Tracing\Bridge\*`                          |
| `OpenTelemetry\Sampling\*`                                | `Observability\Tracing\Sampling\*`                        |
| `OpenTelemetry\Cardinality\*`                             | `Observability\Tracing\Cardinality\*`                     |
| `OpenTelemetry\Instrumentation\*`                         | `Observability\Tracing\Instrumentation\*`                 |
| `OpenTelemetry\Noop\*`                                    | `Observability\Tracing\Noop\*`                            |
| `OpenTelemetry\Propagation\*`                             | `Observability\Tracing\Propagation\*`                     |
| `OpenTelemetry\Config\OpenTelemetryConfig`                | `Observability\Config\ObservabilityConfig`                |
| `OpenTelemetry\Config\OtlpTracesConfig`                   | `Observability\Config\TracingConfig`                      |
| `OpenTelemetry\Config\OtlpMetricsConfig`                  | `Observability\Config\MetricsConfig`                      |
| `OpenTelemetry\Config\OtlpLogsConfig`                     | `Observability\Config\LogsConfig`                         |
| other `OpenTelemetry\Config\*`                            | `Observability\Config\*`                                  |
| `OpenTelemetry\OpenTelemetryExtension`                    | `Observability\ObservabilityExtension`                    |
| `OpenTelemetry\Internal\Export\*`                         | `Observability\Export\Otlp\*`                             |
| `OpenTelemetry\Internal\Protobuf\*`                       | `Observability\Export\Otlp\Protobuf\*`                    |
| `OpenTelemetry\Internal\Transport\*`                      | `Observability\Export\Otlp\Transport\*`                   |
| `OpenTelemetry\Internal\Exception\OpenTelemetryException` | `Observability\Internal\Exception\ObservabilityException` |

This directory can be safely deleted once all references have been migrated.
