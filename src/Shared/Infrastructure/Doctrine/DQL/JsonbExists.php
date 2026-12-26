<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Doctrine\DQL;

use Doctrine\ORM\Query\AST\Functions\FunctionNode;
use Doctrine\ORM\Query\Parser;
use Doctrine\ORM\Query\SqlWalker;
use Doctrine\ORM\Query\TokenType;

/**
 * Whether a jsonb array holds a string, or a jsonb object has it as a key: PostgreSQL's `?`
 * operator by its function name, since DBAL reads a question mark as a parameter.
 */
final class JsonbExists extends FunctionNode
{
    private mixed $json = null;
    private mixed $string = null;

    public function getSql(SqlWalker $sqlWalker): string
    {
        return 'jsonb_exists(' . $this->json->dispatch($sqlWalker) . ', ' . $this->string->dispatch($sqlWalker) . ')';
    }

    public function parse(Parser $parser): void
    {
        $parser->match(TokenType::T_IDENTIFIER);
        $parser->match(TokenType::T_OPEN_PARENTHESIS);

        $this->json = $parser->ArithmeticPrimary();
        $parser->match(TokenType::T_COMMA);
        $this->string = $parser->StringPrimary();

        $parser->match(TokenType::T_CLOSE_PARENTHESIS);
    }
}
