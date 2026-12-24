<?php

declare(strict_types=1);

namespace FmsOData\Query;

use FmsOData\Entity\EntityRef;
use FmsOData\Http\HttpClient;
use FmsOData\Http\HttpRequestOptions;
use FmsOData\Http\ResponseType;
use FmsOData\Scripts\ScriptInvoker;
use FmsOData\Spec\Query\AggregateExpression;
use FmsOData\Spec\Query\AggregateTransformation;
use FmsOData\Spec\Query\ApplyFilterTransformation;
use FmsOData\Spec\Query\ApplyOrderByTransformation;
use FmsOData\Spec\Query\ApplyTopTransformation;
use FmsOData\Spec\Query\ApplyTransformation;
use FmsOData\Spec\Query\CountAggregateExpression;
use FmsOData\Spec\Query\GroupByTransformation;
use FmsOData\Spec\Query\OrderByClause;
use FmsOData\Spec\Query\QueryResult;
use FmsOData\Spec\Query\SortDirection;
use FmsOData\Spec\Scripts\ScriptResult;
use FmsOData\Url;

final class Query
{
    private HttpClient $http;

    private string $baseUrl;

    private string $entitySet;

    /** @var list<string> */
    private array $select = [];

    private ?string $filter = null;

    /** @var list<array{name: string, options: ?array<int, array{string, string|int|float|bool|null}>}> */
    private array $expand = [];

    /** @var list<array{field: string, dir: SortDirection}> */
    private array $orderby = [];

    private ?int $top = null;

    private ?int $skip = null;

    private ?bool $count = null;

    private ?string $apply = null;

    public function __construct(HttpClient $http, string $baseUrl, string $entitySet)
    {
        $this->http = $http;
        $this->baseUrl = $baseUrl;
        $this->entitySet = $entitySet;
    }

    public function select(string ...$fields): self
    {
        foreach ($fields as $field) {
            $this->select[] = $field;
        }

        return $this;
    }

    public function filter(Filter|string|\Closure $input): self
    {
        $expr = $this->resolveFilter($input);
        if ($this->filter === null) {
            $this->filter = $expr;
        } else {
            $this->filter = '(' . $this->filter . ') and (' . $expr . ')';
        }

        return $this;
    }

    public function orWhere(Filter|string|\Closure $input): self
    {
        $expr = $this->resolveFilter($input);
        if ($this->filter === null) {
            $this->filter = $expr;
        } else {
            $this->filter = '(' . $this->filter . ') or (' . $expr . ')';
        }

        return $this;
    }

    public function expand(string $name, ?\Closure $builder = null): self
    {
        $options = null;
        if ($builder !== null) {
            $nested = new self($this->http, $this->baseUrl, $name);
            $builder($nested);
            $options = $nested->buildParams();
        }
        $this->expand[] = ['name' => $name, 'options' => $options];

        return $this;
    }

    public function orderBy(string $field, SortDirection $direction = SortDirection::ASC): self
    {
        $this->orderby[] = ['field' => $field, 'dir' => $direction];

        return $this;
    }

    public function top(int $value): self
    {
        if ($value < 0) {
            throw new \InvalidArgumentException('top() requires a non-negative integer');
        }
        $this->top = $value;

        return $this;
    }

    public function skip(int $value): self
    {
        if ($value < 0) {
            throw new \InvalidArgumentException('skip() requires a non-negative integer');
        }
        $this->skip = $value;

        return $this;
    }

    public function count(bool $enabled = true): self
    {
        $this->count = $enabled;

        return $this;
    }

    /** Set a raw `$apply` expression (FMS 22.0.1+). */
    public function apply(string $expression): self
    {
        $this->apply = $expression;

        return $this;
    }

    /**
     * Aggregate the entity set (FMS 22.0.1+; `$count` requires 26.1.1+).
     *
     * @param list<AggregateExpression|CountAggregateExpression> $expressions
     */
    public function aggregate(array $expressions): self
    {
        return $this->apply(self::aggregateClause($expressions));
    }

    /**
     * Group by fields, optionally with aggregation.
     *
     * @param list<string> $fields
     * @param list<AggregateExpression|CountAggregateExpression> $expressions
     */
    public function groupBy(array $fields, array $expressions = []): self
    {
        return $this->apply(self::groupByClause($fields, $expressions));
    }

    /**
     * Chain `$apply` transformations (FMS 26.1.1+; Claris documents at most three).
     *
     * @param list<ApplyTransformation> $transformations
     */
    public function applyChain(array $transformations): self
    {
        if ($transformations === []) {
            throw new \InvalidArgumentException('applyChain() requires at least one transformation');
        }

        return $this->apply(\implode('/', \array_map(self::transformationClause(...), $transformations)));
    }

    public function toUrl(): string
    {
        $url = $this->baseUrl . '/' . Url::encodePathSegment($this->entitySet);
        $params = $this->buildParams();
        $qs = Url::buildQueryString($params);
        if ($qs !== '') {
            $url .= '?' . $qs;
        }

        return $url;
    }

    public function byKey(string|int|bool $key): EntityRef
    {
        return new EntityRef($this->http, $this->baseUrl, $this->entitySet, $key);
    }

    /**
     * Invoke a FileMaker script in the context of this query's entity set.
     *
     * For record-scope script execution use `EntityRef#script`.
     *
     * @param string|int|float|array<string, mixed>|null $parameter
     *
     * @see https://github.com/fsans/fms-odata-spec/blob/main/docs/06-scripts.md
     */
    public function script(string $name, string|int|float|array|null $parameter = null): ScriptResult
    {
        return (new ScriptInvoker($this->http, $this->baseUrl, $this->entitySet))->run($name, $parameter);
    }

    public function get(): QueryResult
    {
        $data = $this->http->sendJson($this->toUrl());

        $value = [];
        if (\is_array($data) && isset($data['value']) && \is_array($data['value'])) {
            $value = \array_values($data['value']);
        }

        $count = null;
        if (\is_array($data) && isset($data['@odata.count']) && \is_int($data['@odata.count'])) {
            $count = $data['@odata.count'];
        }

        $nextLink = null;
        if (\is_array($data) && isset($data['@odata.nextLink']) && \is_string($data['@odata.nextLink'])) {
            $nextLink = $data['@odata.nextLink'];
        }

        return new QueryResult($value, $count, $nextLink);
    }

    /**
     * @param array<string, mixed> $body
     */
    public function create(array $body): mixed
    {
        $url = $this->baseUrl . '/' . Url::encodePathSegment($this->entitySet);
        $options = new HttpRequestOptions(
            method: 'POST',
            body: \json_encode($body, \JSON_THROW_ON_ERROR),
            responseType: ResponseType::JSON,
        );

        return $this->http->sendJson($url, $options);
    }

    /**
     * @param array<AggregateExpression|CountAggregateExpression> $expressions
     */
    private static function aggregateClause(array $expressions): string
    {
        $parts = \array_map(
            static fn (AggregateExpression|CountAggregateExpression $e): string => $e instanceof CountAggregateExpression
                ? '$count as ' . $e->alias
                : Url::quoteName($e->field) . ' with ' . $e->function->value . ' as ' . $e->alias,
            $expressions,
        );

        return 'aggregate(' . \implode(',', $parts) . ')';
    }

    /**
     * @param array<string> $fields
     * @param array<AggregateExpression|CountAggregateExpression> $expressions
     */
    private static function groupByClause(array $fields, array $expressions): string
    {
        $list = '(' . \implode(',', \array_map(Url::quoteName(...), $fields)) . ')';

        return $expressions === []
            ? "groupby({$list})"
            : "groupby({$list}," . self::aggregateClause($expressions) . ')';
    }

    private static function transformationClause(ApplyTransformation $t): string
    {
        return match (true) {
            $t instanceof AggregateTransformation => self::aggregateClause($t->expressions),
            $t instanceof GroupByTransformation => self::groupByClause(
                $t->expression->fields,
                $t->expression->aggregate ?? [],
            ),
            $t instanceof ApplyFilterTransformation => "filter({$t->filter})",
            $t instanceof ApplyOrderByTransformation => 'orderby(' . \implode(',', \array_map(
                static fn (OrderByClause $o): string => Url::quoteName($o->field) . ' ' . ($o->direction->value ?? 'asc'),
                $t->orderby,
            )) . ')',
            $t instanceof ApplyTopTransformation => "top({$t->count})",
            default => throw new \InvalidArgumentException('Unknown $apply transformation: ' . $t->type()),
        };
    }

    private function resolveFilter(Filter|string|\Closure $input): string
    {
        if ($input instanceof \Closure) {
            $factory = new FilterFactory();
            $result = $factory->raw('');
            $result = $input($factory);
            if (!$result instanceof Filter && !\is_string($result)) {
                throw new \InvalidArgumentException('Filter callback must return a Filter or string');
            }

            return Filter::coerce($result);
        }

        return Filter::coerce($input);
    }

    /**
     * @return array<int, array{string, string|int|float|bool|null}>
     */
    private function buildParams(): array
    {
        $params = [];

        if ($this->select !== []) {
            $params[] = ['$select', \implode(',', $this->select)];
        }

        if ($this->filter !== null) {
            $params[] = ['$filter', $this->filter];
        }

        if ($this->expand !== []) {
            $parts = [];
            foreach ($this->expand as $exp) {
                $part = $exp['name'];
                if ($exp['options'] !== null && $exp['options'] !== []) {
                    $inner = [];
                    foreach ($exp['options'] as [$key, $value]) {
                        if ($value === null || $value === '') {
                            continue;
                        }
                        $inner[] = $key . '=' . (string) $value;
                    }
                    if ($inner !== []) {
                        $part .= '(' . \implode(';', $inner) . ')';
                    }
                }
                $parts[] = $part;
            }
            $params[] = ['$expand', \implode(',', $parts)];
        }

        if ($this->orderby !== []) {
            $parts = [];
            foreach ($this->orderby as $clause) {
                $parts[] = $clause['field'] . ($clause['dir'] === SortDirection::DESC ? ' desc' : '');
            }
            $params[] = ['$orderby', \implode(',', $parts)];
        }

        if ($this->top !== null) {
            $params[] = ['$top', $this->top];
        }

        if ($this->skip !== null) {
            $params[] = ['$skip', $this->skip];
        }

        if ($this->count !== null && $this->count) {
            $params[] = ['$count', 'true'];
        }

        if ($this->apply !== null) {
            $params[] = ['$apply', $this->apply];
        }

        return $params;
    }
}
