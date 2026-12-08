<?php

declare(strict_types=1);

class CuentasModel
{
    public function getIngresos(string $desde, string $hasta): array
    {
        return Database::fetchAll(
            'SELECT id_ingreso AS id, fecha, concepto, cantidad, comentario
             FROM cue_ingresos
             WHERE fecha BETWEEN :desde AND :hasta
             ORDER BY fecha',
            ['desde' => $desde, 'hasta' => $hasta]
        );
    }

    public function getGastos(string $desde, string $hasta): array
    {
        return Database::fetchAll(
            'SELECT id_gasto AS id, fecha, concepto, cantidad, categoria, nota, comentario
             FROM cue_gastos
             WHERE fecha BETWEEN :desde AND :hasta
             ORDER BY fecha',
            ['desde' => $desde, 'hasta' => $hasta]
        );
    }

    public function getMargen(string $anio): float
    {
        $row = Database::fetchOne(
            'SELECT margen FROM cue_ajustes WHERE anio = :anio',
            ['anio' => $anio]
        );

        return $row !== null ? (float) $row->margen : 0.0;
    }

    public function getAnios(): array
    {
        return array_column(
            Database::fetchAll('SELECT DISTINCT anio FROM cue_anual ORDER BY anio DESC'),
            'anio'
        );
    }

    public function getCategorias(): array
    {
        return Database::fetchAll('SELECT id_gasto_categoria AS id, nombre, icono, color FROM cue_gastos_categoria ORDER BY nombre');
    }

    public function getRecordatorios(int $mes): array
    {
        return Database::fetchAll(
            'SELECT * FROM cue_recordatorio WHERE mes = :mes',
            ['mes' => $mes]
        );
    }

    public function guardarIngreso(array $data, int $id): void
    {
        if ($id === 0) {
            Database::query(
                'INSERT INTO cue_ingresos (fecha, concepto, cantidad, comentario)
                 VALUES (:fecha, :concepto, :cantidad, :comentario)',
                $data
            );

            $this->aplicarDeltaResumen((string) $data['fecha'], (float) $data['cantidad'], 0.0);

            return;
        }

        $anterior = $this->getIngreso($id);

        Database::query(
            'UPDATE cue_ingresos SET fecha = :fecha, concepto = :concepto, cantidad = :cantidad, comentario = :comentario
             WHERE id_ingreso = :id',
            $data + ['id' => $id]
        );

        if ($anterior === null) {
            return;
        }

        $deltas = [];
        $this->acumularDelta($deltas, (string) $anterior->fecha, -(float) $anterior->cantidad, 0.0);
        $this->acumularDelta($deltas, (string) $data['fecha'], (float) $data['cantidad'], 0.0);
        $this->aplicarDeltas($deltas);
    }

    public function guardarGasto(array $data, int $id): void
    {
        if ($id === 0) {
            Database::query(
                'INSERT INTO cue_gastos (fecha, concepto, cantidad, categoria, nota, comentario)
                 VALUES (:fecha, :concepto, :cantidad, :categoria, :nota, :comentario)',
                $data
            );

            $this->aplicarDeltaResumen((string) $data['fecha'], 0.0, (float) $data['cantidad']);

            return;
        }

        $anterior = $this->getGasto($id);

        Database::query(
            'UPDATE cue_gastos SET fecha = :fecha, concepto = :concepto, cantidad = :cantidad,
                    categoria = :categoria, nota = :nota, comentario = :comentario
             WHERE id_gasto = :id',
            $data + ['id' => $id]
        );

        if ($anterior === null) {
            return;
        }

        $deltas = [];
        $this->acumularDelta($deltas, (string) $anterior->fecha, 0.0, -(float) $anterior->cantidad);
        $this->acumularDelta($deltas, (string) $data['fecha'], 0.0, (float) $data['cantidad']);
        $this->aplicarDeltas($deltas);
    }

    public function borrarIngreso(int $id): void
    {
        $anterior = $this->getIngreso($id);

        Database::query('DELETE FROM cue_ingresos WHERE id_ingreso = :id', ['id' => $id]);

        if ($anterior !== null) {
            $this->aplicarDeltaResumen((string) $anterior->fecha, -(float) $anterior->cantidad, 0.0);
        }
    }

    public function borrarGasto(int $id): void
    {
        $anterior = $this->getGasto($id);

        Database::query('DELETE FROM cue_gastos WHERE id_gasto = :id', ['id' => $id]);

        if ($anterior !== null) {
            $this->aplicarDeltaResumen((string) $anterior->fecha, 0.0, -(float) $anterior->cantidad);
        }
    }

    public function getIngreso(int $id): ?object
    {
        return Database::fetchOne(
            'SELECT id_ingreso AS id, fecha, concepto, cantidad, comentario FROM cue_ingresos WHERE id_ingreso = :id',
            ['id' => $id]
        );
    }

    public function getGasto(int $id): ?object
    {
        return Database::fetchOne(
            'SELECT id_gasto AS id, fecha, concepto, cantidad, categoria, nota, comentario FROM cue_gastos WHERE id_gasto = :id',
            ['id' => $id]
        );
    }

    public function guardarPlantilla(array $data): void
    {
        Database::query(
            'INSERT INTO cue_plantilla (dia, concepto, cantidad, categoria, tipo)
             VALUES (:dia, :concepto, :cantidad, :categoria, :tipo)',
            $data
        );
    }

    public function getPlantillas(int $tipo): array
    {
        return Database::fetchAll(
            'SELECT * FROM cue_plantilla WHERE tipo = :tipo ORDER BY dia',
            ['tipo' => $tipo]
        );
    }

    public function getPlantilla(int $id): ?object
    {
        return Database::fetchOne(
            'SELECT * FROM cue_plantilla WHERE id_plantilla = :id',
            ['id' => $id]
        );
    }

    private function guardarResumenMes(string $mes, string $anio, array $totales): void
    {
        $existe = Database::fetchOne(
            'SELECT id_anual FROM cue_anual WHERE mes = :mes AND anio = :anio',
            ['mes' => $mes, 'anio' => $anio]
        );

        if ($existe !== null) {
            Database::query(
                'UPDATE cue_anual SET total_ingresos = :total_ingresos, total_gastos = :total_gastos,
                        total_ahorro = :total_ahorro, total_margen = :total_margen
                 WHERE mes = :mes AND anio = :anio',
                $totales + ['mes' => $mes, 'anio' => $anio]
            );

            return;
        }

        Database::query(
            'INSERT INTO cue_anual (mes, anio, total_ingresos, total_gastos, total_ahorro, total_margen)
             VALUES (:mes, :anio, :total_ingresos, :total_gastos, :total_ahorro, :total_margen)',
            $totales + ['mes' => $mes, 'anio' => $anio]
        );
    }

    private function recalcularResumenMes(string $anio, string $mes): void
    {
        $mes = str_pad($mes, 2, '0', STR_PAD_LEFT);
        $desde = $anio . '-' . $mes . '-01';
        $hasta = date('Y-m-t', strtotime($desde));

        $ingresos = Database::fetchOne(
            'SELECT COALESCE(SUM(cantidad), 0) AS total
             FROM cue_ingresos
             WHERE fecha BETWEEN :desde AND :hasta',
            ['desde' => $desde, 'hasta' => $hasta]
        );

        $gastos = Database::fetchOne(
            'SELECT COALESCE(SUM(cantidad), 0) AS total
             FROM cue_gastos
             WHERE fecha BETWEEN :desde AND :hasta',
            ['desde' => $desde, 'hasta' => $hasta]
        );

        $totalIngresos = round((float) ($ingresos->total ?? 0), 2);
        $totalGastos = round((float) ($gastos->total ?? 0), 2);
        $totalAhorro = round($totalIngresos - $totalGastos, 2);
        $totalMargen = round($totalAhorro - $this->getMargen($anio), 2);

        $this->guardarResumenMes($mes, $anio, [
            'total_ingresos' => $totalIngresos,
            'total_gastos'   => $totalGastos,
            'total_ahorro'   => $totalAhorro,
            'total_margen'   => $totalMargen,
        ]);
    }

    private function aplicarDeltaResumen(string $fecha, float $deltaIngresos, float $deltaGastos): void
    {
        $deltas = [];
        $this->acumularDelta($deltas, $fecha, $deltaIngresos, $deltaGastos);
        $this->aplicarDeltas($deltas);
    }

    private function acumularDelta(array &$deltas, string $fecha, float $deltaIngresos, float $deltaGastos): void
    {
        $timestamp = strtotime($fecha);

        if ($timestamp === false) {
            return;
        }

        $anio = date('Y', $timestamp);
        $mes = date('n', $timestamp);
        $clave = $anio . '-' . $mes;

        if (!isset($deltas[$clave])) {
            $deltas[$clave] = [
                'anio'     => $anio,
                'mes'      => $mes,
                'ingresos' => 0.0,
                'gastos'   => 0.0,
            ];
        }

        $deltas[$clave]['ingresos'] += $deltaIngresos;
        $deltas[$clave]['gastos'] += $deltaGastos;
    }

    private function aplicarDeltas(array $deltas): void
    {
        foreach ($deltas as $delta) {
            if (abs($delta['ingresos']) < 0.00001 && abs($delta['gastos']) < 0.00001) {
                continue;
            }

            $resumen = Database::fetchOne(
                'SELECT id_anual, total_ingresos, total_gastos
                 FROM cue_anual
                 WHERE mes = :mes AND anio = :anio',
                ['mes' => $delta['mes'], 'anio' => $delta['anio']]
            );

            if ($resumen === null) {
                $this->recalcularResumenMes((string) $delta['anio'], (string) $delta['mes']);
                continue;
            }

            $totalIngresos = round((float) $resumen->total_ingresos + $delta['ingresos'], 2);
            $totalGastos = round((float) $resumen->total_gastos + $delta['gastos'], 2);
            $totalAhorro = round($totalIngresos - $totalGastos, 2);
            $totalMargen = round($totalAhorro - $this->getMargen((string) $delta['anio']), 2);

            Database::query(
                'UPDATE cue_anual
                 SET total_ingresos = :total_ingresos, total_gastos = :total_gastos,
                     total_ahorro = :total_ahorro, total_margen = :total_margen
                 WHERE id_anual = :id',
                [
                    'total_ingresos' => $totalIngresos,
                    'total_gastos'   => $totalGastos,
                    'total_ahorro'   => $totalAhorro,
                    'total_margen'   => $totalMargen,
                    'id'             => $resumen->id_anual,
                ]
            );
        }
    }

    public function getGastosDetalle(array $filtros): array
    {
        $categoria = (int) ($filtros['categoria'] ?? 0);
        $estado    = (int) ($filtros['estado'] ?? 0);
        $concepto  = (string) ($filtros['concepto'] ?? '');

        $sql = 'SELECT g.id_gasto, g.fecha, g.concepto, g.cantidad, g.nota, g.categoria
                FROM cue_gastos g
                WHERE g.fecha BETWEEN :desde AND :hasta';

        $params = [
            'desde' => $filtros['fecha_desde'],
            'hasta' => $filtros['fecha_hasta'],
        ];

        if ($categoria > 0) {
            $sql .= ' AND g.categoria = :categoria';
            $params['categoria'] = $categoria;
        }

        if ($estado === 0) {
            $sql .= ' AND g.nota > 0';
        } elseif ($estado !== 99) {
            $sql .= ' AND g.nota = :estado';
            $params['estado'] = $estado;
        }

        if ($concepto !== '') {
            $sql .= ' AND g.concepto LIKE :concepto';
            $params['concepto'] = '%' . $concepto . '%';
        }

        $sql .= ' ORDER BY g.fecha';

        return Database::fetchAll($sql, $params);
    }

    public function unirGastos(array $ids): void
    {
        $fecha = '';
        $concepto = '';
        $cantidad = 0;
        $categoria = 0;
        $comentario = '';
        $deltas = [];

        foreach ($ids as $id) {
            $fila = $this->getGasto((int) $id);

            if ($fila === null) {
                continue;
            }

            $fecha = $fila->fecha;
            $concepto .= $fila->concepto . ' + ';
            $cantidad += (float) $fila->cantidad;
            $categoria = $fila->categoria;
            $comentario .= ($fila->comentario) ? $fila->comentario . ' ' : '';

            $this->acumularDelta($deltas, (string) $fila->fecha, 0.0, -(float) $fila->cantidad);

            Database::query('DELETE FROM cue_gastos WHERE id_gasto = :id', ['id' => $id]);
        }

        if ($fecha === '') {
            return;
        }

        Database::query(
            'INSERT INTO cue_gastos (fecha, concepto, cantidad, categoria, comentario)
             VALUES (:fecha, :concepto, :cantidad, :categoria, :comentario)',
            [
                'fecha'      => $fecha,
                'concepto'   => substr($concepto, 0, -3),
                'cantidad'   => $cantidad,
                'categoria'  => $categoria,
                'comentario' => $comentario,
            ]
        );

        $this->acumularDelta($deltas, (string) $fecha, 0.0, (float) $cantidad);
        $this->aplicarDeltas($deltas);
    }

    public function guardarRegistroCsv(array $data, bool $ingreso): void
    {
        if ($ingreso) {
            Database::query(
                'INSERT INTO cue_ingresos (fecha, concepto, cantidad) VALUES (:fecha, :concepto, :cantidad)',
                $data
            );

            $this->aplicarDeltaResumen((string) $data['fecha'], (float) $data['cantidad'], 0.0);

            return;
        }

        $data['cantidad'] = abs((float) $data['cantidad']);
        Database::query(
            'INSERT INTO cue_gastos (fecha, concepto, cantidad) VALUES (:fecha, :concepto, :cantidad)',
            $data
        );

        $this->aplicarDeltaResumen((string) $data['fecha'], 0.0, (float) $data['cantidad']);
    }

    public function guardarAnualCsv(array $data): void
    {
        Database::query(
            'INSERT INTO cue_anual (mes, anio, total_ingresos, total_gastos, total_ahorro, total_margen)
             VALUES (:mes, :anio, :total_ingresos, :total_gastos, :total_ahorro, :total_margen)',
            $data
        );
    }
}