<?php

declare(strict_types=1);

namespace FmsOData\Tests;

use FmsOData\Client;
use FmsOData\Query\Query;
use FmsOData\Spec\Query\AggregateExpression;
use FmsOData\Spec\Query\AggregateFunction;
use FmsOData\Spec\Query\ApplyFilterTransformation;
use FmsOData\Spec\Query\ApplyOrderByTransformation;
use FmsOData\Spec\Query\ApplyTopTransformation;
use FmsOData\Spec\Query\CountAggregateExpression;
use FmsOData\Spec\Query\GroupByExpression;
use FmsOData\Spec\Query\GroupByTransformation;
use FmsOData\Spec\Query\OrderByClause;
use FmsOData\Spec\Query\SortDirection;
use FmsOData\Tests\Support\MockTransport;
use FmsOData\Tests\Support\ResponseFactory;
use FmsOData\Url;
use PHPUnit\Framework\TestCase;

/** FileMaker Server 26.1.1 support. Ports fms-26-1-1.test.ts from fms-odata-js. */
final class Fms2611Test extends TestCase
{
    private function makeClient(string $version = '26.1.1'): Client
    {
        $xml = '<edmx:Edmx xmlns:edmx="x"><edmx:DataServices><Schema Namespace="n">'
            . '<Annotation Term="Org.OData.Core.V1.ProductVersion" String="' . $version . '"/>'
            . '</Schema></edmx:DataServices></edmx:Edmx>';
        $transport = new MockTransport(static fn () => ResponseFactory::xml(200, $xml));

        return Client::create(
            host: 'https://fms.example.com',
            database: 'DB',
            token: 'Basic abc',
            transport: $transport,
        );
    }

    private function query(): Query
    {
        return $this->makeClient()->from('orders');
    }

    private function applyOf(Query $query): string
    {
        return \rawurldecode(\explode('$apply=', $query->toUrl())[1]);
    }

    public function testExactReleaseGate(): void
    {
        self::assertFalse($this->makeClient('26.1.0')->hasFeatureRelease('applyCount'));
        self::assertTrue($this->makeClient('26.1.1')->hasFeatureRelease('applyCount'));
    }

    public function testCountAggregateHasNoField(): void
    {
        $query = $this->query()->aggregate([new CountAggregateExpression('Total')]);

        self::assertStringContainsString('$apply=aggregate($count%20as%20Total)', $query->toUrl());
    }

    public function testNamesWithSpacesOrNonAsciiAreQuoted(): void
    {
        $query = $this->query()->groupBy(
            ['Product ID', '"Quoted Already"', 'Region'],
            [new AggregateExpression('Line Total', AggregateFunction::SUM, 'Total')],
        );

        self::assertSame(
            'groupby(("Product ID","Quoted Already",Region),aggregate("Line Total" with sum as Total))',
            $this->applyOf($query),
        );
        self::assertSame('"位置"', Url::quoteName('位置'));
    }

    public function testApplyChain(): void
    {
        $query = $this->query()->applyChain([
            new ApplyFilterTransformation('Total gt 100'),
            new GroupByTransformation(
                new GroupByExpression(['Product ID'], [new CountAggregateExpression('N')]),
            ),
            new ApplyOrderByTransformation([new OrderByClause('N', SortDirection::DESC)]),
            new ApplyTopTransformation(5),
        ]);

        self::assertSame(
            'filter(Total gt 100)/groupby(("Product ID"),aggregate($count as N))/orderby(N desc)/top(5)',
            $this->applyOf($query),
        );
    }

    public function testApplyChainRejectsEmptyList(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->query()->applyChain([]);
    }

    public function testNestedExpandAndCount(): void
    {
        $query = $this->query()->expand('Lines', static function (Query $lines): void {
            $lines->count()->expand('Product');
        });

        self::assertStringContainsString('$expand=Lines($expand=Product;$count=true)', $query->toUrl());
    }
}
