# Como contribuir

[English](../../CONTRIBUTING.md) | [Português (Brasil)](CONTRIBUTING.md)

## Idioma e documentação

O inglês é o idioma oficial e padrão da documentação, issues, pull requests e
mensagens de commit. A documentação em português brasileiro é mantida como uma
tradução completa: comece pelo [README.pt-BR.md](../../README.pt-BR.md).
Os guias padrão ficam em `docs/`, com traduções em `docs/pt-BR/`.
A documentação dos benchmarks tem edições em
[inglês](../../benchmarks/README.md) e
[PT-BR](../../benchmarks/README.pt-BR.md).

Atualize as duas edições quando mudar um comportamento documentado. Preserve
assinaturas públicas, exemplos, contratos de exceção, medições, ambientes e
referências técnicas. Mantenha o changelog em inglês ao adicionar notas de
versão. Não traduza identificadores da API nem comandos de shell.

## Desenvolvimento e pull requests

Instale as dependências de desenvolvimento com `composer install` no PHP 8.2 ou
superior; o requisito de runtime da biblioteca continua sendo `^8.1`.
Use os scripts do Composer definidos no [composer.json](../../composer.json):

- `composer test`: testes unitários.
- `composer quality:stan`: análise estática.
- `composer quality:cs`: verificação de formatação.
- `composer quality:fix`: aplicação de formatação.
- `composer quality`: análise estática e verificação de formatação.

Mantenha as mudanças focadas e explique o problema, o comportamento resultante
e a validação relevante no pull request. O CI verifica títulos de Conventional
Commits, como `fix: handle queued task cancellation` e
`docs: clarify I/O timeouts`.

Preserve a compatibilidade com a versão mínima do PHP. Benchmarks devem informar
o ambiente e o comando de reprodução; não apresente resultados locais como
garantias portáveis. Mantenha relatórios de auditoria locais no diretório ignorado
`docs/audit/` e resultados gerados de benchmarks no diretório ignorado
`benchmarks/results/`. Nunca versione segredos, credenciais ou dados brutos de
produção.

Para questões de segurança, siga [SECURITY.md](SECURITY.md).
