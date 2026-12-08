<?php

namespace App\Console\Commands;

use App\Models\CatEje;
use App\Models\Indicador;
use App\Services\ActivePlanResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Console\Command;
use PhpOffice\PhpSpreadsheet\IOFactory;

class RevisarObjetivosPlaneacion extends Command
{
    protected $signature = 'sped:revisar-objetivos {archivo : Ruta del archivo Excel} {--execute : Guardar después de validar}';

    protected $description = 'Valida objetivos de planeación sin modificar la base de datos.';

    public function handle(ActivePlanResolver $activePlan): int
    {
        $path = $this->argument('archivo');
        if (!is_file($path) || !is_readable($path)) {
            $this->error('No se puede leer el archivo indicado.');

            return self::FAILURE;
        }

        try {
            $reader = IOFactory::createReaderForFile($path);
            $reader->setReadDataOnly(true);
            $sheet = $reader->load($path)->getActiveSheet();
            $rows = $sheet->toArray(null, true, true, false);
        } catch (\Throwable $exception) {
            $this->error('No se pudo abrir el Excel: '.$exception->getMessage());

            return self::FAILURE;
        }

        $headers = $rows[1] ?? [];
        foreach ([0 => 'No.', 1 => 'Indicador', 3 => 'Programa Derivado', 7 => 'ID - Objetivo', 8 => 'Objetivo'] as $column => $label) {
            if (trim((string) ($headers[$column] ?? '')) !== $label) {
                $this->error("Encabezado inesperado en columna ".($column + 1).": se esperaba {$label}.");

                return self::FAILURE;
            }
        }

        $indicators = Indicador::forPlan($activePlan->id())->select('id', 'nombre', 'programa_derivado', 'indicadorable_type', 'indicadorable_id')->with(['indicadorable', 'programasInstitucionales'])->get()->keyBy('id');
        $errors = [];
        $seen = [];
        $objectives = [];
        $links = 0;
        $records = [];
        $statuses = [];
        $notApplicable = 0;
        $missingSource = 0;
        $rowCount = 0;

        foreach (array_slice($rows, 2) as $offset => $row) {
            if (($row[0] ?? null) === null || trim((string) $row[0]) === '') {
                continue;
            }
            $line = $offset + 3;
            $rowCount++;
            $id = trim((string) $row[0]);
            if (!ctype_digit($id) || isset($seen[$id])) {
                $errors[] = "Fila {$line}: ID inválido o repetido: {$id}.";
                continue;
            }
            $seen[$id] = true;
            $indicator = $indicators->get((int) $id);
            if (!$indicator || $this->normalize($indicator->nombre) !== $this->normalize($row[1] ?? '')) {
                $errors[] = "Fila {$line}: el ID y nombre del indicador no coinciden.";
                continue;
            }
            $instrument = trim((string) ($row[3] ?? ''));
            $notApplicableRow = $this->normalize($row[8] ?? '') === 'no aplica';
            $planAliases = ['plan estatal de desarrollo', 'plan estatal de desarrollo 2024-2030'];
            $parent = $indicator->indicadorable;
            if ($indicator->indicadorable_type === CatEje::class) {
                $validInstrument = in_array($this->normalize($instrument), $planAliases, true);
                $instrumentKey = 'ped:'.$activePlan->id();
            } elseif ($parent !== null) {
                $validInstrument = $this->normalize($parent->nombre) === $this->normalize($instrument);
                $instrumentKey = $indicator->indicadorable_type.':'.$indicator->indicadorable_id;
            } else {
                $matches = $indicator->programasInstitucionales->filter(fn ($program) =>
                    (int) $program->plan_estatal === $activePlan->id()
                    && $this->normalize($program->nombre) === $this->normalize($instrument)
                    && $this->normalize($program->nombre) === $this->normalize($indicator->programa_derivado));
                $validInstrument = $matches->count() === 1;
                $instrumentKey = $validInstrument ? get_class($matches->first()).':'.$matches->first()->id : '';
            }
            if (!$validInstrument) {
                $errors[] = "Fila {$line}: el instrumento no coincide con el indicador {$id}.";
                continue;
            }
            if ($notApplicableRow) {
                if (!empty($row[14]) || !empty($row[18])) {
                    $errors[] = "Fila {$line}: No aplica tiene objetivos adicionales.";
                }
                $statuses[(int) $id] = 'no_aplica';
                $notApplicable++;
                continue;
            }
            if (trim((string) ($row[19] ?? '')) === '') {
                $missingSource++;
            }
            foreach ([[7, 8], [13, 14], [17, 18]] as [$codeColumn, $textColumn]) {
                $code = trim((string) ($row[$codeColumn] ?? ''));
                $text = trim((string) ($row[$textColumn] ?? ''));
                if ($code === '' && $text === '' && $textColumn !== 8) {
                    continue;
                }
                if ($code === '' || $text === '') {
                    $errors[] = "Fila {$line}: falta clave o texto del objetivo.";
                    continue;
                }
                $key = $instrumentKey.'|'.$this->normalize($code);
                if (isset($objectives[$key]) && $objectives[$key] !== $text) {
                    $errors[] = "Fila {$line}: el objetivo {$code} tiene textos contradictorios.";
                    continue;
                }
                $objectives[$key] = $text;
                $themeColumns = $textColumn === 18 ? [15, 16] : [5, 6];
                $records[] = [
                    'indicador_id' => (int) $id,
                    'identidad' => hash('sha256', $activePlan->id().'|'.$key),
                    'clave' => $code,
                    'objetivo' => $text,
                    'clave_tematica' => trim((string) ($row[$themeColumns[0]] ?? '')) ?: null,
                    'tematica' => trim((string) ($row[$themeColumns[1]] ?? '')) ?: null,
                    'documento_fuente' => trim((string) ($row[19] ?? '')) ?: null,
                ];
                $statuses[(int) $id] = 'registrado';
                $links++;
            }
        }

        $this->info($this->option('execute') ? 'Validación previa a la carga.' : 'Revisión sin cambios en la base de datos.');
        $this->line("Filas: {$rowCount}; objetivos distintos: ".count($objectives)."; vínculos: {$links}; no aplica: {$notApplicable}; filas sin fuente: {$missingSource}.");
        foreach ($errors as $error) {
            $this->error($error);
        }

        if ($errors) {
            return self::FAILURE;
        }
        if ($this->option('execute')) {
            DB::transaction(function () use ($records, $statuses, $activePlan): void {
                $newLinks = [];
                foreach ($records as $record) {
                    $indicatorId = $record['indicador_id'];
                    unset($record['indicador_id']);
                    $existing = DB::table('objetivos_planeacion')
                        ->join('indicador_objetivo_planeacion', 'objetivos_planeacion.id', '=', 'indicador_objetivo_planeacion.objetivo_id')
                        ->where('indicador_objetivo_planeacion.indicador_id', $indicatorId)
                        ->where('objetivos_planeacion.plan_id', $activePlan->id())
                        ->where('objetivos_planeacion.clave', $record['clave'])
                        ->select('objetivos_planeacion.identidad')->first();
                    if ($existing !== null) {
                        $record['identidad'] = $existing->identidad;
                    }
                    DB::table('objetivos_planeacion')->updateOrInsert(
                        ['identidad' => $record['identidad']],
                        array_merge($record, ['plan_id' => $activePlan->id(), 'updated_at' => now(), 'created_at' => now()])
                    );
                    $objectiveId = DB::table('objetivos_planeacion')->where('identidad', $record['identidad'])->value('id');
                    $newLinks[$indicatorId][] = $objectiveId;
                    DB::table('indicador_objetivo_planeacion')->updateOrInsert(
                        ['indicador_id' => $indicatorId, 'objetivo_id' => $objectiveId],
                        ['updated_at' => now(), 'created_at' => now()]
                    );
                }
                foreach ($statuses as $indicatorId => $status) {
                    $obsolete = DB::table('indicador_objetivo_planeacion')
                        ->where('indicador_id', $indicatorId)
                        ->whereIn('objetivo_id', DB::table('objetivos_planeacion')
                            ->select('id')->where('plan_id', $activePlan->id()));
                    if (!empty($newLinks[$indicatorId])) {
                        $obsolete->whereNotIn('objetivo_id', $newLinks[$indicatorId]);
                    }
                    $obsolete->delete();
                    DB::table('indicador_estado_objetivos')->updateOrInsert(
                        ['indicador_id' => $indicatorId],
                        ['estado' => $status, 'updated_at' => now(), 'created_at' => now()]
                    );
                }
            });
            $this->info('Objetivos guardados.');
        }

        return self::SUCCESS;
    }

    private function normalize(mixed $value): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', (string) $value)));
    }
}
