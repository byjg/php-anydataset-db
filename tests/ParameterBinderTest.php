<?php

namespace Tests;

use ByJG\AnyDataset\Db\ParameterBinder;
use ByJG\Util\Uri;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ParameterBinderTest extends TestCase
{
    public static function getDataTest()
    {
        $paramIn = [
            'name' => 'John',
            'surname' => 'Doe',
            'age' => 43
        ];

        return [
            [
                new Uri('mysql://host'),
                'insert into value (:name, :surname, :age)',
                'insert into value (:name, :surname, :age)',
                $paramIn,
                $paramIn
            ],
            [
                new Uri('mysql://host'),
                'insert into value (:name, :surname, :age)',
                'insert into value (:name, :surname, :age)',
                $paramIn,
                $paramIn
            ],
            [
                new Uri('mysql://host'),
                'insert into value (:name, :surname, :age, :nonexistant)',
                'insert into value (:name, :surname, :age, null)',
                $paramIn,
                $paramIn
            ],
            [
                new Uri('mysql://host'),
                'insert into value (:name, :surname, :age)',
                'insert into value (:name, :surname, :age)',
                $paramIn,
                $paramIn
            ],
            [
                new Uri('mysql://host'),
                'insert into value (:name, :surname, :age)',
                'insert into value (:name, :surname, :age)',
                $paramIn,
                $paramIn
            ],
            [
                new Uri('mysql://host'),
                'select * from table where :age-1900 > 10',
                'select * from table where :age-1900 > 10',
                $paramIn,
                [
                    'age' => 43
                ]
            ],
            [
                new Uri('mysql://host'),
                'select * from table where :age-1900 > 10',
                'select * from table where :age-1900 > 10',
                $paramIn,
                [
                    'age' => 43
                ]
            ],
            [
                new Uri('mysql://host'),
                'select * from table where age = :aaa and date = :bbb',
                'select * from table where age = null and date = null',
                $paramIn,
                []
            ],
            [
                new Uri('mysql://host'),
                "insert into value (':name', 'a:surname', ':age')",
                "insert into value (':name', 'a:surname', ':age')",
                null,
                []
            ],
            [
                new Uri('mysql://host'),
                "insert into value (':name', 'a:surname', ':age')",
                "insert into value (':name', 'a:surname', ':age')",
                $paramIn,
                []
            ],
            [
                new Uri('mysql://host'),
                "insert into value (':na''me', 43, ':ag''e')",
                "insert into value (':na''me', 43, ':ag''e')",
                null,
                []
            ],
        ];
    }

    #[DataProvider('getDataTest')]
    public function testParameterBinding($uri, $subject, $expected, $paramsIn, $paramsExpected)
    {
        $this->assertEquals(
            [
                $expected,
                $paramsExpected
            ],
            ParameterBinder::prepareParameterBindings(
                $uri,
                $subject,
                $paramsIn
            )
        );
    }

    public static function dataTestPostgres()
    {
        return [
            [
                'SELECT column::text, :name, :surname FROM table WHERE age = :age',
                [
                    'name' => 'John',
                    'surname' => 'Doe',
                    'age' => 43
                ],
            ],
            [
                'SELECT sum(age::numeric) as total FROM table',
                []
            ]
        ];
    }

    #[DataProvider('dataTestPostgres')]
    public function testPostgresTypecast($sql, $paramIn)
    {
        // Test with Postgres type casting (::)
        $uri = new Uri('pgsql://host');

        $this->assertEquals(
            [
                $sql,
                $paramIn
            ],
            ParameterBinder::prepareParameterBindings(
                $uri,
                $sql,
                $paramIn
            )
        );
    }

    public function testParameterKeyWithLeadingColon()
    {
        $this->assertEquals(
            [
                'select * from table where name = :name and age = :age',
                ['name' => 'John', 'age' => 43]
            ],
            ParameterBinder::prepareParameterBindings(
                new Uri('mysql://host'),
                'select * from table where name = :name and age = :age',
                [':name' => 'John', 'age' => 43]
            )
        );
    }

    public function testPositionalParametersAreRejected()
    {
        $this->expectException(InvalidArgumentException::class);
        ParameterBinder::prepareParameterBindings(
            new Uri('mysql://host'),
            'select * from table where name = ? and age = ?',
            ['John', 43]
        );
    }

    public function testNumericNamedPlaceholderIsBound()
    {
        $this->assertEquals(
            [
                'select * from table where name = :0',
                [0 => 'John']
            ],
            ParameterBinder::prepareParameterBindings(
                new Uri('mysql://host'),
                'select * from table where name = :0',
                ['John']
            )
        );
    }

    public function testStrictModeThrowsAndNamesTheMissingPlaceholders()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Missing value for the parameter(s): :age, :date');
        ParameterBinder::prepareParameterBindings(
            new Uri('mysql://host'),
            'select * from table where name = :name and age = :age and date = :date and age2 = :age',
            ['name' => 'John'],
            true
        );
    }

    public function testStrictModeWithAllValuesBinds()
    {
        $this->assertEquals(
            [
                'select * from table where name = :name and age = :age',
                ['name' => 'John', 'age' => null]
            ],
            ParameterBinder::prepareParameterBindings(
                new Uri('mysql://host'),
                'select * from table where name = :name and age = :age',
                [':name' => 'John', 'age' => null],
                true
            )
        );
    }
}
