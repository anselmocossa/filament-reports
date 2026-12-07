<?php

declare(strict_types=1);

namespace Filament\Reports\Servicos;

use Carbon\CarbonImmutable;
use Filament\Reports\Motor\AgregadorDeLinhas;
use Filament\Reports\Motor\AgregadosDoBloco;
use Filament\Reports\Motor\AvaliadorDeFormulas;
use Filament\Reports\Motor\AvaliadorDeRegras;
use Filament\Reports\Motor\ColunasPorLinha;
use Filament\Reports\Motor\ConsultaDoGrafico;
use Filament\Reports\Motor\DefinicaoDeDominio;
use Filament\Reports\Motor\DTO\ColunaCalculada;
use Filament\Reports\Motor\DTO\DimensaoDeRelatorio;
use Filament\Reports\Motor\DTO\EscolhaDeMetrica;
use Filament\Reports\Motor\DTO\MetricaDeRelatorio;
use Filament\Reports\Motor\DTO\PedidoDeConsulta;
use Filament\Reports\Motor\DTO\PedidoDePeriodo;
use Filament\Reports\Motor\FonteDeLinhas;
use Filament\Reports\Motor\FontePronta;
use Filament\Reports\Motor\MedidasDosGraficos;
use Filament\Reports\Motor\MotorDeConsulta;
use Filament\Reports\Motor\RegistoDeDominios;
use Filament\Reports\Servicos\DTO\BlocoDesenhavel;
use Filament\Reports\Servicos\Graficos\PaletaDosGraficos;

/**
 * O servico fino que traduz um bloco no que o ecra desenha: grafico, tabela
 * ou numero. E o UNICO sitio que fala com o motor a partir da camada de UI:
 * os widgets chamam sempre isto, nunca o motor.
 *
 * Aceita as duas origens de um bloco pelo BlocoDesenhavel (ja gravado ou
 * ainda em construcao no assistente) sem repetir a composicao do pedido.
 *
 * Autoriza SEMPRE antes de tocar no motor: mesmo na pre-visualizacao do
 * assistente, um dominio sem modulo ou sem permissao nunca chega a correr
 * uma consulta.
 */
final class DesenhadorDeBlocos
{
    public function __construct(
        private readonly RegistoDeDominios $registo,
        private readonly MotorDeConsulta $motor,
        private readonly AgregadorDeLinhas $agregador,
        private readonly AvaliadorDeFormulas $formulas,
        private readonly AvaliadorDeRegras $regras,
        private readonly ConsultaDoGrafico $consultasDoGrafico,
        private readonly ColunasPorLinha $colunasPorLinha,
        private readonly MedidasDosGraficos $medidasDosGraficos,
    ) {}

    /**
     * @return array{type: string, heading: ?string, data: array{labels: list<string>, datasets: list<array<string, mixed>>}, options: array<string, mixed>}
     */
    public function grafico(BlocoDesenhavel $bloco): array
    {
        $dominio = $this->registo->exigir($bloco->dominio);
        $config = $bloco->config;

        $dimensao = $this->textoOuNulo($config['dimensao'] ?? null);
        $metrica = (string) ($config['metrica'] ?? '');
        $conta = (string) ($config['conta'] ?? MetricaDeRelatorio::SOMA);
        $feitio = (string) ($config['feitio'] ?? 'coluna');

        $textoDaConsulta = $this->textoOuNulo($config['consulta_grafico'] ?? null);
        $consulta = $textoDaConsulta === null ? null : $this->consultasDoGrafico->ler($textoDaConsulta, $dominio);
        if ($consulta !== null) {
            $dimensao = $consulta['dimensao'];
        }

        $aDimensao = $dominio->dimensoes()[$dimensao] ?? null;
        $declaradas = $dominio->metricas();
        $escolhas = [];
        $segunda = $this->textoOuNulo($config['metrica_secundaria'] ?? null);
        $serie = $feitio === 'linha' && $dominio instanceof FonteDeLinhas
            ? $this->textoOuNulo($config['serie_por'] ?? null)
            : null;
        $serie = $serie !== $dimensao && isset($dominio->dimensoes()[$serie]) ? $serie : null;

        $formulasDasSeries = [];
        if ($consulta === null && $dominio instanceof FonteDeLinhas
            && (str_starts_with($metrica, 'medida_') || str_starts_with($segunda ?? '', 'medida_'))) {
            $guardadas = $this->medidasDosGraficos->disponiveis($bloco->tenantId, $dominio);
            foreach (array_unique(array_filter([$metrica, $segunda])) as $chave) {
                $medida = $guardadas->get($chave);
                if ($medida !== null) {
                    $formulasDasSeries[$chave] = $this->medidasDosGraficos->preparar($dominio, $medida->formula);
                    $declaradas[$chave] = new MetricaDeRelatorio($chave, $medida->rotulo(), $chave, [MetricaDeRelatorio::MEDIA]);
                }
            }
        }

        foreach ([$metrica => $conta, ...($segunda !== null && $segunda !== $metrica && $serie === null && in_array($feitio, ['coluna', 'barra', 'linha', 'misto'], true)
            ? [$segunda => (string) ($config['conta_secundaria'] ?? '')]
            : [])] as $chave => $calculo) {
            $declarada = $declaradas[$chave] ?? null;
            if ($declarada !== null) {
                $escolhas[] = new EscolhaDeMetrica($chave, $declarada->permite($calculo) ? $calculo : self::contaPorOmissao($declarada));
            }
        }

        if ($consulta !== null) {
            $declaradas = $consulta['declaradas'];
            $escolhas = $consulta['escolhas'];
            $serie = null;
        }

        $linhas = [];
        if ($escolhas !== [] && $dominio instanceof FonteDeLinhas) {
            $linhasDaFonte = $this->regras->passam($dominio->linhas($bloco->tenantId), $this->regrasAplicadas($bloco));
            if ($consulta !== null) {
                $linhasDaFonte = $this->consultasDoGrafico->filtrar($linhasDaFonte, $consulta['predicado'], $consulta['campos']);
            }
            if ($formulasDasSeries !== []) {
                foreach ($linhasDaFonte as &$linhaDaFonte) {
                    foreach ($formulasDasSeries as $chave => $formula) {
                        $linhaDaFonte[$chave] = $this->medidasDosGraficos->valor($linhaDaFonte, $formula);
                    }
                }
                unset($linhaDaFonte);
            }

            $grupos = array_values(array_filter([$aDimensao ? $dimensao : null, $serie]));
            $linhas = $this->agregador->agregar(
                $linhasDaFonte,
                $grupos,
                $escolhas,
                [],
                array_filter((array) ($config['restringir'] ?? []), fn (mixed $valor): bool => filled($valor)),
                $declaradas,
            );
        } elseif ($escolhas !== []) {
            $linhas = $this->correr($dominio, $bloco, new PedidoDeConsulta(
                dimensao: $dimensao,
                metricas: $escolhas,
                filtrosDoRelatorio: $bloco->filtrosDoRelatorio,
                filtrosDoBloco: array_merge($bloco->filtrosDoBloco, $this->regrasDesteBloco($bloco)),
                periodo: $this->periodoDo($dominio, $bloco),
            ));
        }

        if (($config['ordenar_grafico'] ?? false) && in_array($feitio, ['coluna', 'barra'], true)) {
            $linhas = $this->ordenar($linhas, $escolhas[0]->chaveDeSaida() ?? $metrica, 'desc');
        }

        $categoria = $dominio instanceof FonteDeLinhas ? $dimensao : 'dimensao';
        $rotulos = fn (array $linha): string => self::rotuloDaCategoria($linha[$categoria] ?? null, $aDimensao);
        $labels = array_map($rotulos, $linhas);
        $datasets = [];

        if ($serie === null) {
            foreach ($escolhas as $indice => $escolha) {
                $campoDoRotulo = $indice === 0 ? 'rotulo_da_medida' : 'rotulo_da_segunda_medida';
                $dataset = $this->serieDoGrafico(
                    $consulta['rotulos'][$indice] ?? $this->textoOuNulo($config[$campoDoRotulo] ?? null) ?? $declaradas[$escolha->metrica]->rotulo,
                    array_map(fn (array $linha): ?float => isset($linha[$escolha->chaveDeSaida()]) ? (float) $linha[$escolha->chaveDeSaida()] : null, $linhas),
                    $indice,
                    count($escolhas) === 1 && in_array($feitio, ['donut', 'queijo'], true),
                );
                if ($feitio === 'misto') {
                    $dataset['type'] = $indice === 0 ? 'bar' : 'line';
                    $dataset['order'] = $indice === 0 ? 1 : 0;
                }

                $datasets[] = $dataset;
            }
        } else {
            $labels = array_values(array_unique($labels));
            sort($labels, SORT_NATURAL | SORT_FLAG_CASE);
            foreach (collect($linhas)->groupBy($serie)->sortKeys(SORT_NATURAL | SORT_FLAG_CASE) as $nome => $pontos) {
                $valores = $pontos->mapWithKeys(fn (array $linha): array => [$rotulos($linha) => $linha[$metrica] ?? null]);
                $datasets[] = $this->serieDoGrafico((string) $nome, array_map(
                    fn (string $rotulo): ?float => isset($valores[$rotulo]) ? (float) $valores[$rotulo] : null,
                    $labels,
                ), count($datasets));
            }
        }

        $opcoes = self::opcoesDoGrafico($feitio);
        if (count($datasets) > 1) {
            $opcoes['plugins']['legend']['display'] = true;
        }

        return [
            'type' => self::feitioDoChartJs($feitio),
            'heading' => $bloco->titulo,
            'data' => ['labels' => $labels, 'datasets' => $datasets],
            'options' => $opcoes,
        ];
    }

    /** @param list<float|null> $valores */
    private function serieDoGrafico(string $nome, array $valores, int $indice, bool $sector = false): array
    {
        $fundos = PaletaDosGraficos::preenchimento();
        $contornos = PaletaDosGraficos::contorno();
        $cor = $indice % count($fundos);

        return [
            'label' => $nome,
            'data' => $valores,
            'backgroundColor' => $sector ? $fundos : $fundos[$cor],
            'borderColor' => $sector ? $contornos : $contornos[$cor],
            'borderRadius' => 4,
        ];
    }

    /**
     * @return array{columns: array<string, string>, rows: list<array<string, mixed>>, heading: ?string}
     */
    public function tabela(BlocoDesenhavel $bloco): array
    {
        $dominio = $this->registo->exigir($bloco->dominio);
        $config = $bloco->config;

        if ($dominio instanceof FontePronta) {
            $quadro = $dominio->quadroPronto($bloco->tenantId, $config);

            return [
                'columns' => $quadro['columns'],
                'rows' => array_slice($quadro['rows'], 0, 2000),
                'heading' => $bloco->titulo ?? $dominio->rotulo(),
                // O tecto de uma fonte pronta e 2000, nao o limite do bloco.
                'truncado' => count($quadro['rows']) > 2000,
            ];
        }

        $soDetalhe = filled($config['campos_de_linha'] ?? [])
            && blank($config['dimensoes'] ?? null)
            && blank($config['dimensao'] ?? null)
            && blank($config['colunas'] ?? null)
            && blank($config['agregados'] ?? null);

        if ($soDetalhe) {
            return $this->tabelaDeCampos($dominio, $bloco);
        }

        if ($dominio instanceof FonteDeLinhas) {
            return $this->tabelaDeLinhas($dominio, $bloco);
        }

        $dimensao = $this->textoOuNulo($config['dimensao'] ?? null);
        $ranking = (bool) ($config['ranking'] ?? false);
        $ordenarPor = $this->textoOuNulo($config['ordenar_por'] ?? null);
        $grupo = $ranking ? $this->textoOuNulo($config['lugar_dentro_de'] ?? null) : null;

        if ($grupo !== null && ($grupo === $dimensao || ! isset($dominio->dimensoes()[$grupo]))) {
            $grupo = null;
        }

        $chaves = collect((array) ($config['colunas'] ?? []))
            ->filter(fn (mixed $chave): bool => is_string($chave) && $chave !== '')
            ->values();

        $calculadas = $this->colunasCalculadasDe($config);

        $metricas = $chaves
            ->map(function (string $chave) use ($dominio): ?EscolhaDeMetrica {
                $metrica = $dominio->metricas()[$chave] ?? null;

                return $metrica === null ? null : new EscolhaDeMetrica($chave, self::contaPorOmissao($metrica));
            })
            ->filter()
            ->values()
            ->all();

        $agregados = AgregadosDoBloco::de($dominio, $config['agregados'] ?? []);

        $linhas = $this->correr($dominio, $bloco, new PedidoDeConsulta(
            dimensao: $dimensao,
            metricas: [...$metricas, ...array_column($agregados, 'escolha')],
            filtrosDoRelatorio: $bloco->filtrosDoRelatorio,
            filtrosDoBloco: array_merge($bloco->filtrosDoBloco, $this->regrasDesteBloco($bloco)),
            periodo: $this->periodoDo($dominio, $bloco),
            colunasCalculadas: $calculadas,
            grupo: $grupo,
        ));

        if ($ranking && $ordenarPor !== null) {
            $linhas = $this->comLugar($linhas, $ordenarPor, $grupo === null ? [] : ['grupo']);
        } else {
            $linhas = $this->ordenarTabela($linhas, $config);
        }

        $colunas = [];

        if ($ranking && $ordenarPor !== null) {
            $colunas['lugar'] = 'Lugar';
        }

        if ($grupo !== null) {
            $colunas['grupo'] = $dominio->dimensoes()[$grupo]->rotulo ?? 'Grupo';
        }

        if ($dimensao !== null) {
            $colunas['dimensao'] = $dominio->dimensoes()[$dimensao]->rotulo ?? 'Categoria';
        }

        foreach ($chaves as $chave) {
            $colunas[$chave] = $dominio->metricas()[$chave]->rotulo ?? $chave;
        }

        foreach ($calculadas as $calculada) {
            $colunas[$calculada->chave] = $calculada->rotulo;
        }

        $colunas += array_column($agregados, 'rotulo', 'chave');

        return [
            'columns' => $this->ordenarColunas($colunas, $config),
            'rows' => array_slice($linhas, 0, max($bloco->limite, 1)),
            'heading' => $bloco->titulo,
            // Colunas de categoria: mostram-se como vem (o ano 2026, nao 2 026).
            'categorias' => array_keys(array_intersect_key($colunas, ['grupo' => true, 'dimensao' => true])),
        ];
    }

    /** @return array{label: string, value: float} */
    public function numero(BlocoDesenhavel $bloco): array
    {
        $dominio = $this->registo->exigir($bloco->dominio);
        $config = $bloco->config;

        $metrica = (string) ($config['metrica'] ?? '');
        $conta = (string) ($config['conta'] ?? MetricaDeRelatorio::SOMA);

        if ($metrica === '') {
            return ['label' => $bloco->titulo ?? 'Indicador', 'value' => 0.0];
        }

        $linhas = $dominio instanceof FonteDeLinhas
            ? $this->seriesDeLinhas($dominio, $bloco, null, $metrica, $conta)
            : $this->correr($dominio, $bloco, new PedidoDeConsulta(
                dimensao: null,
                metricas: [new EscolhaDeMetrica($metrica, $conta)],
                filtrosDoRelatorio: $bloco->filtrosDoRelatorio,
                filtrosDoBloco: array_merge($bloco->filtrosDoBloco, $this->regrasDesteBloco($bloco)),
                periodo: $this->periodoDo($dominio, $bloco),
            ));

        $aMetrica = $dominio->metricas()[$metrica] ?? null;

        return [
            'label' => $bloco->titulo ?? $aMetrica?->rotulo ?? 'Indicador',
            'value' => (float) ($linhas[0][$metrica] ?? 0),
        ];
    }

    /**
     * Regras do relatório, as do domínio (quando os dados se misturam) e as
     * deste bloco. As três cortam em conjunto.
     *
     * @return list<array<string, mixed>>
     */
    private function regrasAplicadas(BlocoDesenhavel $bloco): array
    {
        return array_merge($bloco->filtrosDoRelatorio, $bloco->filtrosDoBloco, $this->regrasDesteBloco($bloco));
    }

    /** @return list<array<string, mixed>> */
    private function regrasDesteBloco(BlocoDesenhavel $bloco): array
    {
        return array_values(array_filter(
            (array) ($bloco->config['filtros_do_bloco'] ?? []),
            'is_array',
        ));
    }

    /**
     * Um gráfico ou um número a partir das linhas (Notas): um grupo e uma conta.
     *
     * @return list<array<string, mixed>>
     */
    private function seriesDeLinhas(FonteDeLinhas&DefinicaoDeDominio $dominio, BlocoDesenhavel $bloco, ?string $grupo, string $metrica, string $conta): array
    {
        $declaradas = $dominio->metricas();
        $aMetrica = $declaradas[$metrica] ?? null;

        if ($aMetrica === null) {
            return [];
        }

        if (! $aMetrica->permite($conta)) {
            $conta = self::contaPorOmissao($aMetrica);
        }

        $grupos = ($grupo !== null && isset($dominio->dimensoes()[$grupo])) ? [$grupo] : [];

        return $this->agregador->agregar(
            $this->regras->passam($dominio->linhas($bloco->tenantId), $this->regrasAplicadas($bloco)),
            $grupos,
            [new EscolhaDeMetrica($metrica, $conta)],
            [],
            array_filter((array) ($bloco->config['restringir'] ?? []), fn (mixed $valor): bool => filled($valor)),
            $declaradas,
        );
    }

    /**
     * Tabela de uma fonte de linhas: varios grupos, contas e ordem por
     * qualquer coluna marcada. Sem coluna de lugar.
     *
     * @return array{columns: array<string, string>, rows: list<array<string, mixed>>, heading: ?string}
     */
    private function tabelaDeLinhas(FonteDeLinhas&DefinicaoDeDominio $dominio, BlocoDesenhavel $bloco): array
    {
        $config = $bloco->config;
        $dimensoes = $dominio->dimensoes();
        $metricasDeclaradas = $dominio->metricas();

        $grupos = collect((array) ($config['dimensoes'] ?? []))
            ->filter(fn (mixed $chave): bool => is_string($chave) && isset($dimensoes[$chave]))
            ->values()
            ->all();

        if ($grupos === []) {
            $unica = $this->textoOuNulo($config['dimensao'] ?? null);

            if ($unica !== null && isset($dimensoes[$unica])) {
                $grupos = [$unica];
            }
        }

        $listas = collect((array) ($config['colunas_de_nomes'] ?? []))
            ->filter(fn (mixed $chave): bool => is_string($chave) && isset($dimensoes[$chave]) && ! in_array($chave, $grupos, true))
            ->values()
            ->all();

        $chaves = collect((array) ($config['colunas'] ?? []))
            ->filter(fn (mixed $chave): bool => is_string($chave) && isset($metricasDeclaradas[$chave]))
            ->values();

        $escolhas = $chaves
            ->map(fn (string $chave): EscolhaDeMetrica => new EscolhaDeMetrica($chave, self::contaPorOmissao($metricasDeclaradas[$chave])))
            ->all();

        $agregados = AgregadosDoBloco::de($dominio, $config['agregados'] ?? []);

        $linhas = $this->regras->passam(
            $dominio->linhas($bloco->tenantId),
            $this->regrasAplicadas($bloco),
        );

        $linhas = $this->agregador->agregar(
            $linhas,
            $grupos,
            [...$escolhas, ...array_column($agregados, 'escolha')],
            $listas,
            array_filter((array) ($config['restringir'] ?? []), fn (mixed $valor): bool => filled($valor)),
            $metricasDeclaradas,
        );

        $calculadas = $this->colunasCalculadasDe($config);

        foreach ($linhas as $indice => $linha) {
            foreach ($calculadas as $calculada) {
                $linha[$calculada->chave] = $this->formulas->avaliar($calculada->formula, $linha);
            }

            $linhas[$indice] = $linha;
        }

        $ordenarPor = $this->textoOuNulo($config['ordenar_por'] ?? null);

        $ranking = ($config['ranking'] ?? false) && $ordenarPor !== null && $chaves->containsStrict($ordenarPor);

        if ($ranking) {
            $gruposDoRanking = array_intersect(
                array_filter((array) ($config['lugar_dentro_de'] ?? []), 'is_string'),
                $grupos,
            );
            $linhas = $this->comLugar($linhas, $ordenarPor, $gruposDoRanking);
        } else {
            $linhas = $this->ordenarTabela($linhas, $config);
        }

        $linhas = array_map(function (array $linha): array {
            foreach ($linha as $chave => $valor) {
                if ($valor === null) {
                    $linha[$chave] = 'sem dados';
                }
            }

            return $linha;
        }, $linhas);

        $colunas = $ranking ? ['lugar' => 'Lugar'] : [];

        foreach ($grupos as $grupo) {
            $colunas[$grupo] = $dimensoes[$grupo]->rotulo;
        }

        foreach ($listas as $lista) {
            $colunas[$lista] = $dimensoes[$lista]->rotulo;
        }

        foreach ($chaves as $chave) {
            $colunas[$chave] = $metricasDeclaradas[$chave]->rotulo;
        }

        foreach ($calculadas as $calculada) {
            $colunas[$calculada->chave] = $calculada->rotulo;
        }

        $colunas += array_column($agregados, 'rotulo', 'chave');

        return [
            'columns' => $this->ordenarColunas($colunas, $config),
            'rows' => array_slice($linhas, 0, max($bloco->limite, 1)),
            'heading' => $bloco->titulo,
            'categorias' => array_values(array_unique([...$grupos, ...$listas])),
        ];
    }

    private function tabelaDeCampos(DefinicaoDeDominio $dominio, BlocoDesenhavel $bloco): array
    {
        $config = $bloco->config;
        $colunas = array_intersect_key($dominio->colunasDoDetalhe(), array_fill_keys(
            array_filter((array) ($config['campos_de_linha'] ?? []), 'is_string'),
            true,
        ));
        $chaves = array_keys($colunas);
        $calculadas = [];
        foreach (array_slice((array) ($config['calculos_por_linha'] ?? []), 0, 10) as $definicao) {
            $chave = $definicao['chave'] ?? null;
            if (is_string($chave) && preg_match('/^calculada_[a-f0-9]{32}$/D', $chave)) {
                $calculadas[$chave] = $this->colunasPorLinha->preparar($dominio, $definicao);
                $calculadas[$chave]['rotulo'] = $definicao['rotulo'];
            }
        }

        $campos = array_values(array_unique(array_merge($chaves, ...array_values(array_map(fn (array $calculo): array => array_keys($calculo['campos']), $calculadas)))));
        $limite = max($bloco->limite, 1);

        if ($dominio instanceof FonteDeLinhas) {
            $linhas = $this->regras->passam($dominio->linhas($bloco->tenantId), $this->regrasAplicadas($bloco));
            $restricoes = array_filter((array) ($config['restringir'] ?? []), fn (mixed $valor): bool => filled($valor));
            $linhas = array_values(array_filter($linhas, static function (array $linha) use ($restricoes): bool {
                foreach ($restricoes as $chave => $valor) {
                    if ((string) ($linha[$chave] ?? '') !== (string) $valor) {
                        return false;
                    }
                }

                return true;
            }));
        } else {
            $linhas = $this->motor->linhasDoDetalhe($dominio, $bloco->tenantId, new PedidoDeConsulta(
                dimensao: null,
                metricas: [],
                filtrosDoRelatorio: $bloco->filtrosDoRelatorio,
                filtrosDoBloco: array_merge($bloco->filtrosDoBloco, $this->regrasDesteBloco($bloco)),
                periodo: $this->periodoDo($dominio, $bloco),
            ), $campos);
        }

        $rotulos = [];
        foreach ($colunas as $chave => $rotulo) {
            $rotulos['linha_'.$chave] = $rotulo;
        }

        foreach ($calculadas as $chave => $calculo) {
            $rotulos[$chave] = $calculo['rotulo'];
        }

        $ordenar = filled($config['ordens'] ?? []);
        $resultado = [];
        foreach ($linhas as $linha) {
            $seleccionada = [];
            foreach ($chaves as $chave) {
                $seleccionada['linha_'.$chave] = $linha[$chave] ?? null;
            }
            foreach ($calculadas as $chave => $calculo) {
                $seleccionada[$chave] = $this->colunasPorLinha->calcular($calculo, $linha);
            }

            $resultado[] = $seleccionada;

            if (! $ordenar && count($resultado) >= $limite) {
                break;
            }
            if ($ordenar && count($resultado) >= 2 * $limite) {
                $resultado = array_slice($this->ordenarTabela($resultado, $config), 0, $limite);
            }
        }

        return [
            'columns' => $this->ordenarColunas($rotulos, $config),
            'rows' => array_slice($this->ordenarTabela($resultado, $config), 0, $limite),
            'heading' => $bloco->titulo,
            'categorias' => array_map(fn (string $chave): string => 'linha_'.$chave, $chaves),
        ];
    }

    /** @param array<string, string> $colunas */
    private function ordenarColunas(array $colunas, array $config): array
    {
        $rotulos = array_filter((array) ($config['rotulos_das_colunas'] ?? []), fn (mixed $rotulo): bool => is_string($rotulo) && trim($rotulo) !== '');
        $colunas = array_replace($colunas, array_intersect_key($rotulos, $colunas));

        $ordem = array_filter((array) ($config['ordem_das_colunas'] ?? []), 'is_string');
        $ordenadas = [];

        foreach ($ordem as $chave) {
            if (isset($colunas[$chave])) {
                $ordenadas[$chave] = $colunas[$chave];
            }
        }

        return $ordenadas + $colunas;
    }

    private function ordenarTabela(array $linhas, array $config): array
    {
        $ordenarPor = $this->textoOuNulo($config['ordenar_por'] ?? null);
        $ordens = $config['ordens'] ?? ($ordenarPor === null ? [] : [
            ['coluna' => $ordenarPor, 'sentido' => $config['sentido'] ?? 'desc'],
        ]);

        foreach (array_reverse($ordens) as $ordem) {
            $coluna = $this->textoOuNulo($ordem['coluna'] ?? null);
            if ($coluna !== null) {
                $linhas = $this->ordenar($linhas, $coluna, (string) ($ordem['sentido'] ?? 'asc'));
            }
        }

        return $linhas;
    }

    /**
     * @param  list<array<string, mixed>>  $linhas
     * @return list<array<string, mixed>>
     */
    private function ordenar(array $linhas, string $chave, string $sentido): array
    {
        $desc = $sentido !== 'asc';

        usort($linhas, function (array $a, array $b) use ($chave, $desc): int {
            $esquerda = $a[$chave] ?? null;
            $direita = $b[$chave] ?? null;
            $esquerdaNumerica = is_numeric($esquerda);
            $direitaNumerica = is_numeric($direita);

            if ($esquerdaNumerica && $direitaNumerica) {
                $comparacao = (float) $esquerda <=> (float) $direita;

                return $desc ? -$comparacao : $comparacao;
            }

            if ($esquerdaNumerica !== $direitaNumerica) {
                return $esquerdaNumerica ? -1 : 1;
            }

            $comparacao = strcasecmp((string) $esquerda, (string) $direita);

            return $desc ? -$comparacao : $comparacao;
        });

        return $linhas;
    }

    /**
     * O lugar é 1 para a nota mais alta. Empate partilha o lugar e o seguinte
     * salta. Sem nota, a linha fica no fim e o lugar fica por preencher.
     *
     * @param  list<array<string, mixed>>  $linhas
     * @return list<array<string, mixed>>
     */
    private function comLugar(array $linhas, string $metrica, array $gruposDoRanking): array
    {
        $grupos = collect($linhas)->groupBy(fn (array $linha): string => serialize(
            array_intersect_key($linha, array_fill_keys($gruposDoRanking, true)),
        ));

        $resultado = [];

        foreach ($grupos as $itens) {
            $ordenadas = collect($itens)->sortBy(function (array $linha) use ($metrica): float {
                $valor = $linha[$metrica] ?? null;

                return is_numeric($valor) ? -1 * (float) $valor : INF;
            })->values();

            $lugar = 0;
            $vistos = 0;
            $anterior = null;

            foreach ($ordenadas as $linha) {
                $valor = $linha[$metrica] ?? null;

                if (! is_numeric($valor)) {
                    $linha['lugar'] = 'sem dados';
                    $resultado[] = $linha;

                    continue;
                }

                $vistos++;
                $numero = (float) $valor;

                if ($anterior === null || abs($anterior - $numero) > 0.001) {
                    $lugar = $vistos;
                    $anterior = $numero;
                }

                $linha['lugar'] = (string) $lugar;
                $resultado[] = $linha;
            }
        }

        return $resultado;
    }

    /** @return list<array<string, mixed>> */
    private function correr(DefinicaoDeDominio $dominio, BlocoDesenhavel $bloco, PedidoDeConsulta $pedido): array
    {
        return $this->motor->correr($dominio, $bloco->tenantId, $pedido);
    }

    /**
     * @param  array<string, mixed>  $config
     * @return list<ColunaCalculada>
     */
    private function colunasCalculadasDe(array $config): array
    {
        return collect((array) ($config['colunas_calculadas'] ?? []))
            ->filter(fn (mixed $item): bool => is_array($item) && filled($item['chave'] ?? null) && filled($item['formula'] ?? null))
            ->map(fn (array $item): ColunaCalculada => new ColunaCalculada(
                chave: (string) $item['chave'],
                rotulo: (string) ($item['rotulo'] ?? $item['chave']),
                formula: (string) $item['formula'],
            ))
            ->values()
            ->all();
    }

    /**
     * Uma coluna de tabela usa sempre a soma, a nao ser que a metrica nao a
     * permita, e ai cai na primeira conta que a metrica declara (nos alunos,
     * por exemplo, so ha contagem).
     */
    private static function contaPorOmissao(MetricaDeRelatorio $metrica): string
    {
        if ($metrica->permite(MetricaDeRelatorio::SOMA)) {
            return MetricaDeRelatorio::SOMA;
        }

        return $metrica->agregacoes[0] ?? MetricaDeRelatorio::SOMA;
    }

    /**
     * O periodo do relatorio aplicado a ESTE bloco. `datas.colunas` e um mapa
     * dominio => coluna, e nao uma coluna so, porque um relatorio pode
     * misturar dominios com colunas de data diferentes (os alunos tem entrada
     * e nascimento; as matriculas tem criacao e confirmacao). Sem entrada
     * para o dominio, cai na primeira coluna declarada.
     */
    private function periodoDo(DefinicaoDeDominio $dominio, BlocoDesenhavel $bloco): ?PedidoDePeriodo
    {
        $periodo = $bloco->datas['periodo'] ?? null;

        if (! is_string($periodo) || $periodo === '') {
            return null;
        }

        $colunas = (array) ($bloco->datas['colunas'] ?? []);
        $coluna = $colunas[$bloco->dominio] ?? array_key_first($dominio->colunasDeData());

        if (! is_string($coluna) || $coluna === '') {
            return null;
        }

        return new PedidoDePeriodo(
            colunaDeData: $coluna,
            periodo: $periodo,
            de: $this->textoOuNulo($bloco->datas['de'] ?? null),
            ate: $this->textoOuNulo($bloco->datas['ate'] ?? null),
        );
    }

    private function textoOuNulo(mixed $valor): ?string
    {
        return (is_string($valor) && $valor !== '') ? $valor : null;
    }

    /**
     * O feitio em portugues para o tipo do Chart.js. "Barra" e uma coluna
     * deitada: o mesmo bar, com o eixo trocado.
     */
    private static function feitioDoChartJs(string $feitio): string
    {
        return match ($feitio) {
            'linha' => 'line',
            'queijo' => 'pie',
            'donut' => 'doughnut',
            default => 'bar',
        };
    }

    /** @return array<string, mixed> */
    private static function opcoesDoGrafico(string $feitio): array
    {
        $opcoes = [
            'plugins' => ['legend' => ['display' => false]],
            'scales' => ['y' => ['beginAtZero' => true]],
        ];

        if ($feitio === 'barra') {
            $opcoes['indexAxis'] = 'y';
            $opcoes['scales'] = ['x' => ['beginAtZero' => true]];
        }

        if (in_array($feitio, ['queijo', 'donut'], true)) {
            unset($opcoes['scales']);
            $opcoes['plugins']['legend']['display'] = true;
        }

        return $opcoes;
    }

    /**
     * O rotulo da categoria no eixo. Numa dimensao temporal vem a data
     * truncada pelo proprio dominio (sempre texto de data do Postgres) e
     * escreve-se curta; numa dimensao de relacao ou de codigos o motor ja
     * entregou o rotulo humano.
     */
    private static function rotuloDaCategoria(mixed $valor, ?DimensaoDeRelatorio $dimensao): string
    {
        if ($valor === null) {
            return 'sem dados';
        }

        if ($dimensao?->eTemporal()) {
            try {
                $data = CarbonImmutable::parse((string) $valor);

                return match ($dimensao->chave) {
                    'mes' => $data->translatedFormat('m/Y'),
                    'ano_nascimento' => $data->format('Y'),
                    default => $data->format('d/m/Y'),
                };
            } catch (\Throwable) {
                return (string) $valor;
            }
        }

        return (string) $valor;
    }
}
