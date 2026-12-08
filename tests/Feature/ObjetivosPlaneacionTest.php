<?php

namespace Tests\Feature;

use App\Models\CatEje;
use App\Models\CatPlanEstatalDesarrollo;
use App\Models\Institucion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class ObjetivosPlaneacionTest extends TestCase
{
    use RefreshDatabase;

    public function test_institutional_objective_uses_the_principal_program_relationship(): void
    {
        $plan = CatPlanEstatalDesarrollo::create(['nombre' => 'PED', 'gobernador' => 'Gobernador']);
        config()->set('sped.active_plan_id', $plan->id);
        $institution = Institucion::create(['nombre' => 'Institución', 'titular' => 'Titular']);
        $primary = (new \App\Models\CatProgramaDerivadoInstitucional())->forceFill(['nombre' => 'Programa principal', 'tipo' => 'Institucional', 'imagen' => 'imagen', 'descripcion' => 'Descripción', 'color' => '#000000', 'plan_estatal' => $plan->id]);
        $primary->save();
        $other = (new \App\Models\CatProgramaDerivadoInstitucional())->forceFill(['nombre' => 'Programa vinculado', 'tipo' => 'Institucional', 'imagen' => 'imagen', 'descripcion' => 'Descripción', 'color' => '#000000', 'plan_estatal' => $plan->id]);
        $other->save();
        $indicator = \App\Models\Indicador::create(['nombre' => 'Indicador', 'programa_derivado' => 'Programa principal', 'programa' => 'PI.1', 'cod_tematica' => 'T1', 'tematica' => 'Tema', 'id_institucion' => $institution->id, 'linea_base' => 2023, 'dato_linea_base' => 1, 'meta_anio' => 2030, 'meta' => 2, 'meta_2024' => 2, 'unidad_medida' => 'Porcentaje', 'fuente' => 'Fuente', 'descripcion' => 'Descripción', 'periodicidad' => 'Anual', 'cobertura' => 'Estatal', 'tendencia' => 'Mayor es mejor', 'fecha_actualizacion' => '2026-01-01', 'formula' => 'Dato']);
        $indicator->programasInstitucionales()->attach([$primary->id, $other->id]);
        $sheet = new Spreadsheet();
        $sheet->getActiveSheet()->fromArray([['Datos'], ['No.', 'Indicador', 'Institución responsable', 'Programa Derivado', 'Programa', 'ID - Temática', 'Temática', 'ID - Objetivo', 'Objetivo'], [$indicator->id, 'Indicador', null, 'Programa principal', null, null, null, 'PI.1', 'Objetivo institucional']]);
        $file = tempnam(sys_get_temp_dir(), 'objetivos');
        try {
            (new Xlsx($sheet))->save($file);
            $this->artisan('sped:revisar-objetivos', ['archivo' => $file, '--execute' => true])->assertExitCode(0);
            $this->assertDatabaseCount('indicador_objetivo_planeacion', 1);
            $sheet->getActiveSheet()->setCellValue('D3', 'Programa vinculado');
            (new Xlsx($sheet))->save($file);
            $this->artisan('sped:revisar-objetivos', ['archivo' => $file, '--execute' => true])->assertExitCode(1);
            $this->assertDatabaseCount('indicador_objetivo_planeacion', 1);
        } finally {
            unlink($file);
        }
    }

    public function test_review_reports_objectives_and_no_aplica_without_writing(): void
    {
        $plan = CatPlanEstatalDesarrollo::create(['nombre' => 'Plan Estatal de Desarrollo 2024-2030', 'gobernador' => 'Gobernador']);
        config()->set('sped.active_plan_id', $plan->id);
        $eje = CatEje::create(['nombre' => 'Eje', 'numero' => 1, 'plan_id' => $plan->id]);
        $institution = Institucion::create(['nombre' => 'Institución', 'titular' => 'Titular']);
        $data = ['nombre' => 'Indicador', 'programa_derivado' => $plan->nombre, 'programa' => 'Eje', 'cod_tematica' => 'T1', 'tematica' => 'Tema', 'id_institucion' => $institution->id, 'linea_base' => 2023, 'dato_linea_base' => 1, 'meta_anio' => 2030, 'meta' => 2, 'meta_2024' => 2, 'unidad_medida' => 'Porcentaje', 'fuente' => 'Fuente', 'descripcion' => 'Descripción', 'periodicidad' => 'Anual', 'cobertura' => 'Estatal', 'tendencia' => 'Mayor es mejor', 'fecha_actualizacion' => '2026-01-01', 'formula' => 'Dato'];
        $indicator = $eje->indicadores()->create(array_merge($data, ['programa_derivado' => 'Plan Estatal de Desarrollo']));
        $second = $eje->indicadores()->create(array_merge($data, ['nombre' => 'Otro']));
        $sheet = new Spreadsheet();
        $sheet->getActiveSheet()->fromArray([
            ['Datos'],
            ['No.', 'Indicador', 'Institución responsable', 'Programa Derivado', 'Programa', 'ID - Temática', 'Temática', 'ID - Objetivo', 'Objetivo'],
            [$indicator->id, 'Indicador', null, $plan->nombre, null, null, null, '1.1', 'Objetivo uno', null, null, null, null, '1.2', 'Objetivo dos'],
            [$second->id, 'Otro', null, 'Plan Estatal de Desarrollo', null, null, null, 'No aplica', 'No aplica'],
        ]);
        $file = tempnam(sys_get_temp_dir(), 'objetivos');
        (new Xlsx($sheet))->save($file);
        try {
            $this->artisan('sped:revisar-objetivos', ['archivo' => $file])
                ->expectsOutputToContain('objetivos distintos: 2; vínculos: 2; no aplica: 1')
                ->assertExitCode(0);
            $this->assertDatabaseCount('objetivos_planeacion', 0);
            $this->assertDatabaseCount('indicador_estado_objetivos', 0);
            $this->artisan('sped:revisar-objetivos', ['archivo' => $file, '--execute' => true])->assertExitCode(0);
            $this->artisan('sped:revisar-objetivos', ['archivo' => $file, '--execute' => true])->assertExitCode(0);
            $this->assertDatabaseCount('objetivos_planeacion', 2);
            $this->assertDatabaseCount('indicador_objetivo_planeacion', 2);
            $this->assertDatabaseHas('indicador_estado_objetivos', ['indicador_id' => $second->id, 'estado' => 'no_aplica']);
            $this->post(route('datos-abiertos-ped.json'), ['parametro' => 'indicadores-ped'])
                ->assertOk()->assertJsonPath('data.0.objetivo', 'Objetivo uno ; Objetivo dos')
                ->assertJsonPath('data.1.objetivo', 'No aplica')
                ->assertJsonMissingPath('data.0.objetivos');
            $csv = $this->post(route('datos-abiertos-ped.csv'), ['parametro' => 'indicadores-ped'])->assertOk()->streamedContent();
            $this->assertStringContainsString('Objetivo uno', $csv);
            $this->assertStringContainsString('Objetivo dos', $csv);
            $this->assertStringContainsString('No aplica', $csv);
            $excel = $this->post(route('datos-abiertos-ped'), ['parametro' => 'indicadores-ped', 'nombre_archivo' => 'objetivos'])->assertOk();
            $output = \PhpOffice\PhpSpreadsheet\IOFactory::load($excel->baseResponse->getFile()->getPathname())->getActiveSheet();
            $this->assertSame('Objetivo uno ; Objetivo dos', $output->getCell('AP2')->getValue());
            $this->assertSame('No aplica', $output->getCell('AP3')->getValue());

            $sheet->getActiveSheet()->setCellValue('H3', '1.3');
            $sheet->getActiveSheet()->setCellValue('I3', 'Objetivo actualizado');
            $sheet->getActiveSheet()->setCellValue('N3', null);
            $sheet->getActiveSheet()->setCellValue('O3', null);
            $sheet->getActiveSheet()->setCellValue('H4', '1.4');
            $sheet->getActiveSheet()->setCellValue('I4', 'Objetivo incorporado');
            (new Xlsx($sheet))->save($file);
            $this->artisan('sped:revisar-objetivos', ['archivo' => $file, '--execute' => true])->assertExitCode(0);
            $this->assertDatabaseCount('indicador_objetivo_planeacion', 2);
            $this->assertDatabaseHas('indicador_estado_objetivos', ['indicador_id' => $second->id, 'estado' => 'registrado']);
            $this->post(route('datos-abiertos-ped.json'), ['parametro' => 'indicadores-ped'])
                ->assertOk()->assertJsonPath('data.0.objetivo', 'Objetivo actualizado')
                ->assertJsonPath('data.1.objetivo', 'Objetivo incorporado');

            $sheet->getActiveSheet()->setCellValue('B3', 'Nombre incorrecto');
            (new Xlsx($sheet))->save($file);
            $this->artisan('sped:revisar-objetivos', ['archivo' => $file])
                ->expectsOutputToContain('el ID y nombre del indicador no coinciden')
                ->assertExitCode(1);
            $this->assertDatabaseCount('indicador_objetivo_planeacion', 2);
        } finally {
            unlink($file);
        }
    }
}
