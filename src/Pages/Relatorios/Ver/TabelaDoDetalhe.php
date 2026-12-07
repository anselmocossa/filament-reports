<?php

declare(strict_types=1);

namespace Filament\Reports\Pages\Relatorios\Ver;

use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Reports\Ligadores\Empresa;
use Filament\Reports\Models\BlocoDeRelatorio;
use Filament\Reports\Motor\RegistoDeDominios;
use Filament\Reports\Pages\Relatorios\Ver\Apoio\ConsultaDoDetalhe;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Filament\Support\Contracts\HasLabel;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Pagination\LengthAwarePaginator;
use Livewire\Component;

/**
 * O destino do detalhe: as linhas CRUAS, sem agrupar, do dominio do bloco,
 * filtradas pela categoria em que se carregou e com as colunas escolhidas no
 * passo do detalhe.
 *
 * Repete a autorizacao do dominio, falha fechada: nunca confia que so se
 * chega aqui por um link ja validado, que um pedido directo a querystring
 * passa pela MESMA verificacao.
 */
class TabelaDoDetalhe extends Component implements HasActions, HasSchemas, HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use InteractsWithTable;

    public string $relatorio;

    public string $bloco;

    public string $categoria;

    public ?string $de = null;

    public ?string $ate = null;

    /** @var view-string */
    protected string $view = 'filament-panels::resources.relation-manager';

    public function render(): View
    {
        return view($this->view);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            EmbeddedTable::make(),
        ]);
    }

    protected function registo(): RegistoDeDominios
    {
        return app(RegistoDeDominios::class);
    }

    protected function linha(): ?BlocoDeRelatorio
    {
        $escola = app(Empresa::class)->actual();

        if ($escola === null) {
            return null;
        }

        return BlocoDeRelatorio::query()
            ->withoutGlobalScope('tenant')
            ->where('tenant_id', $escola)
            ->where('relatorio_id', $this->relatorio)
            ->find($this->bloco);
    }

    /** @return array{columns: array<string, string>, rows: list<array<string, mixed>>} */
    protected function payload(): array
    {
        $bloco = $this->linha();

        if ($bloco === null) {
            return ['columns' => [], 'rows' => []];
        }

        $dominio = $this->registo()->encontrar($bloco->dominio);

        if ($dominio === null || ! $this->registo()->pode(auth()->user(), $dominio)) {
            return ['columns' => [], 'rows' => []];
        }

        $linhas = app(ConsultaDoDetalhe::class)->correr(
            $dominio,
            $bloco->tenant_id,
            $bloco,
            $this->categoria,
            $this->de,
            $this->ate,
        );

        if ($linhas === null) {
            return ['columns' => [], 'rows' => []];
        }

        $disponiveis = $dominio->colunasDoDetalhe();
        $usadas = array_intersect(array_keys($disponiveis), (array) ($bloco->colunas_do_detalhe ?? []));

        $colunas = [];

        foreach ($usadas as $chave) {
            $colunas[str_replace('.', '__', (string) $chave)] = $disponiveis[$chave];
        }

        return ['columns' => $colunas, 'rows' => $linhas];
    }

    public function table(Table $table): Table
    {
        $payload = $this->payload();
        $colunas = $payload['columns'];

        return $table
            ->identifier('detalhe')
            ->records(fn (int $page, int $recordsPerPage): LengthAwarePaginator => new LengthAwarePaginator(
                items: collect($payload['rows'])->forPage($page, $recordsPerPage),
                total: count($payload['rows']),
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
                    ->formatStateUsing(fn (mixed $state): string => self::celula($state))
                    ->searchable()
                    ->toggleable())
                ->values()
                ->all())
            ->emptyStateHeading('Sem linhas nesta categoria')
            ->emptyStateIcon('heroicon-o-table-cells');
    }

    private static function celula(mixed $state): string
    {
        if ($state === null) {
            return 'sem dados';
        }

        if ($state instanceof \DateTimeInterface) {
            return $state->format('d/m/Y');
        }

        if ($state instanceof \BackedEnum) {
            return $state instanceof HasLabel ? $state->getLabel() : (string) $state->value;
        }

        if (is_bool($state)) {
            return $state ? 'Sim' : 'Não';
        }

        if (is_numeric($state)) {
            return (string) $state;
        }

        return (string) $state;
    }
}
