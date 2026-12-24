<?php

namespace App\Tests\Link;

use App\Link\CodeGenerator;
use PHPUnit\Framework\TestCase;
use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;

class CodeGeneratorTest extends TestCase
{
    public function testCodesUseOnlyTheAlphabetAndSevenCharacters(): void
    {
        $generator = new CodeGenerator();
        $codes = [];

        for ($draw = 0; $draw < 1000; ++$draw) {
            $code = $generator->generate();
            $this->assertSame(7, \strlen($code), $code);
            $this->assertSame('', trim($code, CodeGenerator::ALPHABET), \sprintf('« %s » sort de l\'alphabet.', $code));
            $this->assertMatchesRegularExpression('/^'.CodeGenerator::PATTERN.'$/', $code);
            $codes[$code] = true;
        }

        $this->assertCount(1000, $codes, 'Mille tirages, mille codes différents.');
    }

    public function testThePatternMatchesExactlyTheAlphabet(): void
    {
        $matching = '';
        foreach (range(0, 255) as $byte) {
            $character = \chr($byte);
            if (1 === preg_match('/^'.CodeGenerator::PATTERN.'$/D', str_repeat($character, 7))) {
                $matching .= $character;
            }
        }

        $expected = str_split(CodeGenerator::ALPHABET);
        sort($expected);
        $this->assertSame(implode('', $expected), $matching, 'Le motif accepte les caractères de l\'alphabet, et aucun autre.');
        $this->assertSame(55, \strlen(CodeGenerator::ALPHABET), '8 chiffres, 23 minuscules (ni i, l, o), 24 majuscules (ni I, O).');
        $this->assertSame(55, \strlen(count_chars(CodeGenerator::ALPHABET, 3)), 'Aucun caractère en double.');
        $this->assertSame(0, preg_match('/^'.CodeGenerator::PATTERN.'$/D', 'abcdefg1'), 'Sept caractères exactement.');
        $this->assertSame(0, preg_match('/^'.CodeGenerator::PATTERN.'$/D', 'abcdef'));
    }

    public function testASeededRandomizerGivesTheSameCodes(): void
    {
        $first = new CodeGenerator(new Randomizer(new Xoshiro256StarStar(hash('sha256', 'graine', true))));
        $second = new CodeGenerator(new Randomizer(new Xoshiro256StarStar(hash('sha256', 'graine', true))));

        $this->assertSame([$first->generate(), $first->generate()], [$second->generate(), $second->generate()]);
    }
}
