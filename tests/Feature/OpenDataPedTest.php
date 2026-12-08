<?php

namespace Tests\Feature;

use App\Models\CatPlanEstatalDesarrollo;
use App\Models\CatEje;
use App\Models\CatProgramaDerivadoSectorial;
use App\Models\CatProgramaDerivadoInstitucional;
use App\Models\DatoAnual;
use App\Models\Institucion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OpenDataPedTest extends TestCase
{
    use RefreshDatabase;

    public function test_transversal_exports_use_the_active_plan_axis_relationship(): void
    {
        $plan = CatPlanEstatalDesarrollo::create(['nombre' => 'PED prueba', 'gobernador' => 'Gobernador']);
        $otherPlan = CatPlanEstatalDesarrollo::create(['nombre' => 'Otro PED', 'gobernador' => 'Gobernador']);
        config()->set('sped.active_plan_id', $plan->id);
        $institution = Institucion::create(['nombre' => 'Institución', 'titular' => 'Titular']);
        $attributes = [
            'nombre' => 'Indicador transversal', 'programa_derivado' => 'Plan Estatal de Desarrollo 2024-2030',
            'programa' => 'Por Amor a Puebla', 'cod_tematica' => 'T1', 'tematica' => 'Tema',
            'id_institucion' => $institution->id, 'linea_base' => 2023, 'dato_linea_base' => 10,
            'meta_anio' => 2030, 'meta' => 20, 'meta_2024' => 20, 'unidad_medida' => 'Porcentaje',
            'fuente' => 'Fuente', 'descripcion' => 'Descripción', 'periodicidad' => 'Anual',
            'cobertura' => 'Estatal', 'tendencia' => 'Mayor es mejor', 'formula' => 'Dato / meta', 'fecha_actualizacion' => '2026-01-01',
        ];
        $axis = CatEje::create(['nombre' => 'Por Amor a Puebla', 'numero' => 6, 'plan_id' => $plan->id]);
        $indicator = $axis->indicadores()->create($attributes);
        $otherAxis = CatEje::create(['nombre' => 'Otro eje', 'numero' => 5, 'plan_id' => $plan->id]);
        $otherAxis->indicadores()->create(array_merge($attributes, ['nombre' => 'Otro eje']));
        $otherPlanAxis = CatEje::create(['nombre' => 'Eje anterior', 'numero' => 6, 'plan_id' => $otherPlan->id]);
        $otherPlanAxis->indicadores()->create(array_merge($attributes, ['nombre' => 'Otro plan']));

        $parameters = ['parametro' => 'indicadores-eje6-ped', 'nombre_archivo' => 'eje6'];
        $this->post(route('datos-abiertos-ped.json'), $parameters)->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $indicator->id);
        $csv = $this->post(route('datos-abiertos-ped.csv'), $parameters)->assertOk()->streamedContent();
        $this->assertStringContainsString('Indicador transversal', $csv);
        $this->assertStringNotContainsString('Otro eje', $csv);
        $excel = $this->post(route('datos-abiertos-ped'), $parameters)->assertOk();
        $sheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($excel->baseResponse->getFile()->getPathname())->getActiveSheet();
        $this->assertSame('Indicador transversal', $sheet->getCell('B2')->getValue());
        $this->assertEmpty($sheet->getCell('B3')->getValue());
    }

    public function test_ped_exports_include_only_the_selected_axis_of_the_active_plan(): void
    {
        $plan = CatPlanEstatalDesarrollo::create(['nombre' => 'PED activo', 'gobernador' => 'Gobernador']);
        $otherPlan = CatPlanEstatalDesarrollo::create(['nombre' => 'Otro PED', 'gobernador' => 'Gobernador']);
        config()->set('sped.active_plan_id', $plan->id);
        $institution = Institucion::create(['nombre' => 'Institución', 'titular' => 'Titular']);
        $attributes = [
            'programa_derivado' => 'Plan Estatal de Desarrollo 2024-2030', 'programa' => 'Texto distinto',
            'cod_tematica' => 'T1', 'tematica' => 'Tema', 'id_institucion' => $institution->id,
            'linea_base' => 2023, 'dato_linea_base' => 10, 'meta_anio' => 2030, 'meta' => 20,
            'meta_2024' => 20, 'unidad_medida' => 'Porcentaje', 'fuente' => 'Fuente',
            'descripcion' => 'Descripción', 'periodicidad' => 'Anual', 'cobertura' => 'Estatal',
            'tendencia' => 'Mayor es mejor', 'formula' => 'Dato / meta', 'fecha_actualizacion' => '2026-01-01',
        ];
        $indicators = [];
        foreach (range(1, 6) as $number) {
            $axis = CatEje::create(['nombre' => "Eje {$number}", 'numero' => $number, 'plan_id' => $plan->id]);
            $indicators[$number] = $axis->indicadores()->create(array_merge($attributes, ['nombre' => "Indicador eje {$number}"]));
        }
        $otherAxis = CatEje::create(['nombre' => 'Eje anterior', 'numero' => 1, 'plan_id' => $otherPlan->id]);
        $otherAxis->indicadores()->create(array_merge($attributes, ['nombre' => 'Indicador otro plan']));
        $program = CatProgramaDerivadoSectorial::create(['nombre' => 'Programa prueba', 'color' => '#000000', 'icono' => 'fa-chart-line', 'plan_estatal' => $plan->id, 'documento' => 'https://example.test']);
        $program->indicadores()->create(array_merge($attributes, ['nombre' => 'Indicador derivado']));

        foreach (range(0, 6) as $number) {
            $parameters = ['parametro' => $number === 0 ? 'indicadores-ped' : "indicadores-eje{$number}-ped", 'nombre_archivo' => "prueba-{$number}"];
            $expected = $number === 0 ? array_values($indicators) : [$indicators[$number]];
            $json = $this->post(route('datos-abiertos-ped.json'), $parameters)->assertOk()->assertJsonCount(count($expected), 'data')->json('data');
            $this->assertEqualsCanonicalizing(array_map(fn ($indicator) => $indicator->id, $expected), array_column($json, 'id'));
            $csv = $this->post(route('datos-abiertos-ped.csv'), $parameters)->assertOk()->streamedContent();
            $excel = $this->post(route('datos-abiertos-ped'), $parameters)->assertOk();
            $sheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($excel->baseResponse->getFile()->getPathname())->getActiveSheet();
            $names = [];
            for ($row = 2; $row <= count($expected) + 1; $row++) {
                $names[] = $sheet->getCell("B{$row}")->getValue();
            }
            foreach ($expected as $indicator) {
                $this->assertStringContainsString($indicator->nombre, $csv);
            }
            $this->assertEqualsCanonicalizing(array_map(fn ($indicator) => $indicator->nombre, $expected), $names);
            $this->assertStringNotContainsString('Indicador otro plan', $csv);
            $this->assertStringNotContainsString('Indicador derivado', $csv);
            $this->assertEmpty($sheet->getCell('B' . (count($expected) + 2))->getValue());
        }
    }

    public function test_exports_use_validated_data_and_latest_year_results(): void
    {
        $plan = CatPlanEstatalDesarrollo::create(['nombre' => 'PED prueba', 'gobernador' => 'Gobernador']);
        config()->set('sped.active_plan_id', $plan->id);
        $program = CatProgramaDerivadoSectorial::create(['nombre' => 'Programa prueba', 'color' => '#000000', 'icono' => 'fa-chart-line', 'plan_estatal' => $plan->id, 'documento' => 'https://example.test']);
        $institution = Institucion::create(['nombre' => 'Institución', 'titular' => 'Titular']);
        $indicator = $program->indicadores()->create([
            'nombre' => 'Indicador prueba', 'programa_derivado' => 'Programa Sectorial', 'programa' => 'Programa prueba',
            'cod_tematica' => 'T1', 'tematica' => 'Tema', 'id_institucion' => $institution->id,
            'linea_base' => 2023, 'dato_linea_base' => 10, 'meta_anio' => 2030, 'meta' => 20,
            'meta_2024' => 20, 'unidad_medida' => 'Porcentaje', 'fuente' => 'Fuente', 'descripcion' => 'Descripción',
            'periodicidad' => 'Anual', 'cobertura' => 'Estatal', 'tendencia' => 'Mayor es mejor',
            'fecha_actualizacion' => '2026-01-01', 'formula' => 'Dato / meta',
        ]);
        DatoAnual::create(['id_indicador' => $indicator->id, 'anio' => 2024, 'valor_dato' => 12, 'resultados' => 'Resultado anterior', 'validado' => true]);
        DatoAnual::create(['id_indicador' => $indicator->id, 'anio' => 2025, 'valor_dato' => 18, 'resultados' => null, 'validado' => true]);
        DatoAnual::create(['id_indicador' => $indicator->id, 'anio' => 2026, 'valor_dato' => 99, 'resultados' => 'Sin validar', 'validado' => false]);

        $institutional = (new CatProgramaDerivadoInstitucional())->forceFill(['nombre' => 'Institucional prueba', 'tipo' => 'Institucional', 'imagen' => 'imagen', 'descripcion' => 'Descripción', 'color' => '#000000', 'plan_estatal' => $plan->id]);
        $institutional->save();
        $institutional->indicadores()->attach($indicator);

        $this->get(route('ficha-tecnica.show', $indicator))->assertOk()
            ->assertSee('Sin resultados registrados para el último año.')
            ->assertSee('Moderado')->assertSee('90.00%');
        $this->post(route('datos-abiertos-ped.json'), ['parametro' => 'programas-institucionales'])
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $indicator->id);
        $this->get('/datos-abiertos-ped')->assertOk()->assertSee('Programas Derivados')->assertSee('programas-sectoriales');
        $this->post(route('datos-abiertos-ped.json'), ['parametro' => 'programas-sectoriales'])
            ->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.resultados', 'Sin resultados registrados para el último año.')
            ->assertJsonPath('data.0.frecuencia_de_medicion', 'Anual')
            ->assertJsonPath('data.0.metodo_de_calculo', 'Dato / meta')
            ->assertJsonPath('data.0.responsable', 'Institución')
            ->assertJsonPath('data.0.avance', 90)
            ->assertJsonPath('data.0.semaforizacion', 'Moderado')
            ->assertJsonPath('data.0.datos_anuales_historico.dato_2026', null);
        $excel = $this->post(route('datos-abiertos-ped'), ['parametro' => 'programas-sectoriales', 'nombre_archivo' => 'prueba'])->assertOk();
        $sheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($excel->baseResponse->getFile()->getPathname())->getActiveSheet();
        $this->assertSame('Sin resultados registrados para el último año.', $sheet->getCell('AK2')->getValue());
        $this->assertSame('Moderado', $sheet->getCell('AM2')->getValue());
        $this->assertSame('Frecuencia de medición', $sheet->getCell('M1')->getValue());
        $this->assertSame('Método de cálculo', $sheet->getCell('P1')->getValue());
        $this->assertSame('Responsable', $sheet->getCell('AI1')->getValue());
        $this->assertEmpty($sheet->getCell('AD2')->getValue());
        $csv = $this->post(route('datos-abiertos-ped.csv'), ['parametro' => 'programas-sectoriales'])->assertOk()->streamedContent();
        $this->assertStringContainsString('Sin resultados registrados para el último año.', $csv);
        $this->assertStringContainsString('Moderado', $csv);
        $this->assertStringContainsString('Frecuencia de medición', $csv);
        $this->assertStringContainsString('Método de cálculo', $csv);
        $this->assertStringContainsString('Responsable', $csv);
        $this->assertStringNotContainsString('Sin validar', $csv);
        $this->post(route('datos-abiertos-ped.json'), ['parametro' => 'programas-especiales'])->assertJsonCount(0, 'data');
        $this->post(route('datos-abiertos-ped.json'), ['parametro' => 'invalid'])->assertStatus(400);

        DatoAnual::where('id_indicador', $indicator->id)->delete();
        $this->post(route('datos-abiertos-ped.json'), ['parametro' => 'programas-sectoriales'])
            ->assertOk()->assertJsonPath('data.0.avance', null)
            ->assertJsonPath('data.0.semaforizacion', 'Solo línea base');
    }
}


