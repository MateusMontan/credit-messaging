# 0004 - Laravel 12 em vez de Laravel 11

**Status:** aceita

## Contexto

O plano inicial previa Laravel 11. Ao gerar o projeto, o `composer create-project laravel/laravel:^11.0` falhou: o Composer bloqueou todas as versões 11.31 a 11.57.2 do `laravel/framework`, porque todas têm avisos de segurança publicados. O Laravel 11 já saiu da janela de correções de segurança.

## Decisão

Usar Laravel 12, o sucessor direto do 11 (PHP 8.3, mesma estrutura de pastas, PHPUnit e Artisan).

A alternativa de manter o 11 desligando o bloqueio de advisories do Composer foi descartada: deixaria um repositório público com dependência vulnerável.

## Consequências

- Nenhuma mudança relevante nos conceitos, nos testes ou no código de mensageria.
- O projeto passa a depender de uma versão com suporte de segurança.
- Os comentários e a documentação que citavam Laravel 11 foram atualizados.
