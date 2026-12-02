<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AnswerCheckerTest extends TestCase
{
    #[DataProvider('rightAnswers')]
    public function testAcceptsTheRightNumberHoweverItIsWritten(string $expected, string $typed): void
    {
        $this->assertTrue(AnswerChecker::isCorrect($typed, $expected), "'$typed' should answer '$expected'");
    }

    public static function rightAnswers(): array
    {
        return [
            ['8', '8'], ['8', '8 penguins'], ['8', 'There are 8 penguins.'], ['8', ' 8! '], ['8', 'eight'],
            ['8', 'Eight penguins'], ['8', '8.0'], ['8', '16/2'], ['8', 'the answer is 8'], ['8 penguins', '8'],
            ['3/4', '3/4'], ['3/4', '6/8'], ['3/4', '0.75'], ['3/4', '.75'], ['3/4', '75/100'], ['3/4', '3 / 4 of the pizza'],
            ['0.75', '3/4'], ['0.5', '1/2'], ['0.5', '½'], ['1/2', '0.50'], ['2.5', '2 1/2'], ['2.5', '5/2'], ['2 1/3', '7/3'],
            ['1000', '1,000'], ['1,000', '1000 steps'], ['21', 'twenty-one'], ['21', 'twenty one'], ['100', 'a hundred'],
            ['-3', '-3'], ['-3', '−3 degrees'], ['50%', '50'], ['50', '50%'], ['$12', '12 dollars'], ['12.50', '$12.5'],
            ['7 and 1', '7 and 1'], ['7 and 1', '1, 7'], ['7 and 1', 'Lena gets 7 coins and Omar gets 1'],
            ['9, 7, 3', '9 7 3'], ['9, 7, 3', '3, 7 and 9'],
            ['12 or 21', '21'], ["12\n21", '12'], ['6 | 6.0 | half a dozen', 'half a dozen'],
            ['Tuesday', 'tuesday'], ['Tuesday', 'It is Tuesday!'], ['the red jar', 'Red jar'], ['Sam', 'i think it is sam'],
        ];
    }

    #[DataProvider('wrongAnswers')]
    public function testRejectsWrongAnswers(string $expected, string $typed): void
    {
        $this->assertFalse(AnswerChecker::isCorrect($typed, $expected), "'$typed' should not answer '$expected'");
    }

    public static function wrongAnswers(): array
    {
        return [
            ['8', '9'], ['8', '80'], ['8', '18'], ['8', '0.8'], ['8', '8.5'], ['8', ''], ['8', '   '], ['8', 'penguins'],
            ['8', '1 2 3 4 5 6 7 8 9'],              // listing every number is not an answer
            ['8', '8 or 9'], ['8', '7 or 8'],        // nor is hedging
            ['3/4', '4/3'], ['3/4', '3'], ['3/4', '0.7'], ['3/4', '3.4'],
            ['7 and 1', '7'], ['7 and 1', '7 and 2'], ['7 and 1', '7, 1 and 3'],
            ['-3', '3'], ['3', '-3'],
            ['Tuesday', 'Wednesday'], ['the red jar', 'the blue jar'], ['', '8'], ['8', '8/0'],
        ];
    }

    public function testNumbersAreReadAsFractionsInLowestTerms(): void
    {
        $this->assertSame(['8/1'], AnswerChecker::numbersIn('8 penguins'));
        $this->assertSame(['3/4', '3/4', '3/4'], AnswerChecker::numbersIn('6/8 = 0.75 = 75/100'));
        $this->assertSame(['7/3'], AnswerChecker::numbersIn('2 1/3 pizzas'));
        $this->assertSame(['3/1', '4/1'], AnswerChecker::numbersIn('between 3-4'), 'a hyphen between numbers is not a minus sign');
        $this->assertSame(['-5/2'], AnswerChecker::numbersIn('-2.5'));
        $this->assertSame(['1/8'], AnswerChecker::numbersIn('0.5/4'));
        $this->assertSame([], AnswerChecker::numbersIn('no numbers here'));
        $this->assertSame(['12/1', '1/1'], AnswerChecker::numbersIn('12 jars, one lid'));
    }

    public function testAStoredAnswerIsUsableWhenItHasANumberOrAWord(): void
    {
        $this->assertTrue(AnswerChecker::isUsable('8'));
        $this->assertTrue(AnswerChecker::isUsable('Tuesday'));
        $this->assertFalse(AnswerChecker::isUsable(''));
        $this->assertFalse(AnswerChecker::isUsable(' ... '));
        $this->assertSame(['12', '21', '30'], AnswerChecker::alternatives("12 or 21\n30"));
    }
}
