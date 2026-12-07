<?php

declare(strict_types=1);

namespace Filament\Reports\Widgets;

use Filament\Reports\Servicos\DesenhadorDeBlocos;
use Filament\Reports\Widgets\Concerns\ConstroiBlocoDesenhavel;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget as BaseWidget;
use Illuminate\Pagination\LengthAwarePaginator;
use RuntimeException;

/**
 * A tabela de um bloco. Fica com o TableWidget do Filament e nao com um
 * componente proprio: o Table::records() aceita dados fora do Eloquent em
 * qualquer anfitriao, e o motor devolve uma lista de arrays, nunca um
 * Builder. E o mesmo padrao da pre-visualizacao da troca de dados.
 *
 * Paginada (10, 25 ou 50 linhas por pagina) sobre as linhas que o motor
 * devolve: o tecto vem do limite do BlocoDesenhavel (500 fora do assistente,
 * 50 dentro dele; 2000 numa fonte pronta). Sem paginacao, uma tabela de 500
 * linhas fazia da pagina do relatorio um scroll sem fim. Quando a tabela
 * chega ao tecto, a descricao diz que sao as primeiras linhas e, no
 * relatorio, que a lista completa esta na exportacao em Excel (a mesma frase
 * do PDF).
 */
class TabelaDoRelatorio extends BaseWidget
{
    use ConstroiBlocoDesenhavel;

    protected static bool $isLazy = true;

    protected int|string|array $columnSpan = 'full';

    /** @var array<string, mixed>|null */
    private ?array $desenhado = null;

    public function table(Table $table): Table
    {
        $payload = $this->payload();
        $colunas = $payload['columns'] ?? [];
        $categorias = array_fill_keys((array) ($payload['categorias'] ?? []), true);

        return $table
            ->heading($payload['heading'] ?? null)
            ->description($this->avisoDeCorte($payload))
            // Cada bloco e uma tabela com o seu identificador: a pagina de uma nao muda as outras.
            ->identifier($this->bloco === null ? null : 'bloco'.$this->bloco)
            ->records(fn (int $page, int $recordsPerPage): LengthAwarePaginator => new LengthAwarePaginator(
                items: collect($payload['rows'] ?? [])->forPage($page, $recordsPerPage),
                total: count($payload['rows'] ?? []),
                perPage: $recordsPerPage,
                currentPage: $page,
                // Varias tabelas na mesma pagina: o paginador leva o nome de pagina da tabela.
                options: ['pageName' => $this->getTablePaginationPageName()],
            ))
            ->paginated([10, 25, 50])
            ->defaultPaginationPageOption(10)
            ->columns(collect($colunas)
                ->map(fn (string $rotulo, string $chave): TextColumn => TextColumn::make($chave)
                    ->label($rotulo)
                    ->formatStateUsing(fn (mixed $state): string => self::celula($chave, $state, isset($categorias[$chave])))
                    ->alignEnd(fn (): bool => ! isset($categorias[$chave]) && self::colunaNumerica($chave, $payload['rows'] ?? []))
                    ->toggleable($this->configuracao === null))
                ->values()
                ->all())
            ->emptyStateHeading('Sem dados para esta configuração')
            ->emptyStateDescription('Muda o domínio, o agrupamento ou os filtros do bloco.')
            ->emptyStateIcon('heroicon-o-table-cells');
    }

    /**
     * Uma tabela que chegou ao tecto do motor mostra so as primeiras linhas.
     * Fora do assistente (limite de 500) acrescenta onde esta o resto.
     *
     * @param  array<string, mixed>  $payload
     */
    private function avisoDeCorte(array $payload): ?string
    {
        $linhas = count($payload['rows'] ?? []);
        $limite = $this->blocoDesenhavel()?->limite ?? 0;
        $cortada = $payload['truncado'] ?? ($limite > 0 && $linhas >= $limite);

        if (! $cortada || $linhas === 0) {
            return null;
        }

        $aviso = $linhas === 1
            ? 'Primeira linha.'
            : 'Primeiras '.number_format($linhas, 0, ',', ' ').' linhas.';

        return $limite >= 500
            ? $aviso.' A lista completa está na exportação em Excel.'
            : $aviso;
    }

    /**
     * Texto à esquerda. Um número, à direita. A amostra é a primeira célula
     * preenchida da coluna.
     *
     * @param  list<array<string, mixed>>  $linhas
     */
    private static function colunaNumerica(string $chave, array $linhas): bool
    {
        foreach ($linhas as $linha) {
            $valor = $linha[$chave] ?? null;

            if ($valor === null || $valor === '') {
                continue;
            }

            return is_numeric($valor);
        }

        return false;
    }

    /**
     * Uma medida numerica sai com espaco nos milhares e virgula decimal. Uma
     * categoria (ano, turma, numero de aluno) sai como vem.
     */
    public static function celula(string $chave, mixed $state, bool $categoria = false): string
    {
        if ($chave === 'dimensao' || $categoria) {
            return $state === null ? 'sem dados' : (string) $state;
        }

        if (! is_numeric($state)) {
            return (string) ($state ?? 'sem dados');
        }

        $valor = (float) $state;

        return floor($valor) === $valor
            ? number_format($valor, 0, ',', ' ')
            : number_format($valor, 2, ',', ' ');
    }

    /** @return array<string, mixed> */
    private function payload(): array
    {
        if ($this->desenhado !== null) {
            return $this->desenhado;
        }

        $bloco = $this->blocoDesenhavel();

        if ($bloco === null) {
            return $this->desenhado = ['columns' => [], 'rows' => [], 'heading' => null];
        }

        try {
            return $this->desenhado = app(DesenhadorDeBlocos::class)->tabela($bloco);
        } catch (RuntimeException) {
            return $this->desenhado = ['columns' => [], 'rows' => [], 'heading' => null];
        }
    }
}
