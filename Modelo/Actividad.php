<?php

require_once __DIR__ . '/../Config/conexion.php';

class Actividad
{
    private $conexion;

    public function __construct()
    {
        $conexionDb = new Conexion();
        $this->conexion = $conexionDb->conectar();
    }

    public function obtenerActividades()
    {
        $sql = "SELECT * FROM actividades
                ORDER BY fechaEvento ASC";

        $consulta = $this->conexion->prepare($sql);
        $consulta->execute();

        return $consulta->fetchAll();
    }

    public function guardar($datos)
    {
        $sql = "INSERT INTO actividades
                (nombreActividad, fechaEvento, municipio)
                VALUES
                (:nombreActividad, :fechaEvento, :municipio)";

        $consulta = $this->conexion->prepare($sql);

        return $consulta->execute([
            ':nombreActividad' => $datos['nombreActividad'],
            ':fechaEvento' => $datos['fechaEvento'],
            ':municipio' => $datos['municipio']
        ]);
    }

    public function cantidadActividades($anio)
    {
        $sql = "SELECT COUNT(*) AS cantidad
                FROM actividades
                WHERE YEAR(fechaEvento) = :anio";

        $consulta = $this->conexion->prepare($sql);

        $consulta->execute([
            ':anio' => $anio
        ]);

        return $consulta->fetch();
    }

    public function filtrarMunicipio($municipio)
    {
        $sql = "SELECT * FROM actividades
                WHERE municipio = :municipio
                ORDER BY fechaEvento ASC";

        $consulta = $this->conexion->prepare($sql);

        $consulta->execute([
            ':municipio' => $municipio
        ]);

        return $consulta->fetchAll();
    }

    public function editar($datos)
    {
        $this->conexion->beginTransaction();

        try {

            $sql = "SELECT fechaEvento, aporteFondo
                    FROM actividades
                    WHERE idActividad = :idActividad
                    FOR UPDATE";

            $consulta = $this->conexion->prepare($sql);

            $consulta->execute([
                ':idActividad' => $datos['idActividad']
            ]);

            $actividad = $consulta->fetch();

            if (!$actividad) {
                $this->conexion->rollBack();
                return false;
            }

            if ($actividad['aporteFondo'] !== null) {
                http_response_code(409);
                throw new Exception(
                    "El recaudo ya fue distribuido"
                );
            }

            $totalRecaudado = $datos['totalRecaudado'] ?? null;

            if ($totalRecaudado !== null) {

                $hoy = (new DateTimeImmutable(
                    "today",
                    new DateTimeZone("America/Bogota")
                ))->format("Y-m-d");

                if ($actividad['fechaEvento'] >= $hoy ||
                    $datos['fechaEvento'] >= $hoy) {

                    http_response_code(400);

                    throw new Exception(
                        "La actividad aun no ha finalizado"
                    );
                }

                $this->distribuirRecaudo(
                    $datos['idActividad'],
                    $totalRecaudado
                );
            }

            $sql = "UPDATE actividades SET
                    nombreActividad = :nombreActividad,
                    fechaEvento = :fechaEvento,
                    municipio = :municipio,
                    totalRecaudado = :totalRecaudado
                    WHERE idActividad = :idActividad";

            $consulta = $this->conexion->prepare($sql);

            $consulta->execute([
                ':nombreActividad' => $datos['nombreActividad'],
                ':fechaEvento' => $datos['fechaEvento'],
                ':municipio' => $datos['municipio'],
                ':totalRecaudado' => $totalRecaudado,
                ':idActividad' => $datos['idActividad']
            ]);

            $this->conexion->commit();

            return true;

        } catch (Throwable $error) {

            if ($this->conexion->inTransaction()) {
                $this->conexion->rollBack();
            }

            throw $error;
        }
    }

    private function distribuirRecaudo($idActividad, $totalRecaudado)
    {
        if (!is_numeric($totalRecaudado) ||
            $totalRecaudado < 0 ||
            $totalRecaudado > 9999999999.99 ||
            !preg_match('/^\d+(\.\d{1,2})?$/', (string)$totalRecaudado)) {

            http_response_code(400);

            throw new Exception(
                "Ingrese un total recaudado valido"
            );
        }

        $sql = "SELECT idParticipacion
                FROM actividades_asociado
                WHERE idActividad = :idActividad
                ORDER BY idParticipacion
                FOR UPDATE";

        $consulta = $this->conexion->prepare($sql);

        $consulta->execute([
            ':idActividad' => $idActividad
        ]);

        $participantes = $consulta->fetchAll();

        $cantidad = count($participantes);

        if ($cantidad === 0) {

            http_response_code(400);

            throw new Exception(
                "La actividad no tiene participantes"
            );
        }

        $totalCentavos = (int) round($totalRecaudado * 100);

        $fondoCentavos = intdiv($totalCentavos, 2);

        $asociadosCentavos = $totalCentavos - $fondoCentavos;

        $aporteFondo = $fondoCentavos / 100;

        $valorIndividual = intdiv($asociadosCentavos, $cantidad);

        $sobrante = $asociadosCentavos % $cantidad;

        $sql = "UPDATE actividades
                SET aporteFondo = :aporteFondo
                WHERE idActividad = :idActividad";

        $consulta = $this->conexion->prepare($sql);

        $consulta->execute([
            ':aporteFondo' => $aporteFondo,
            ':idActividad' => $idActividad
        ]);

        $sql = "UPDATE actividades_asociado
                SET valorRecibido = :valorRecibido
                WHERE idParticipacion = :idParticipacion";

        $consulta = $this->conexion->prepare($sql);

        foreach ($participantes as $participante) {

            $valorRecibido = $valorIndividual;

            if ($sobrante > 0) {
                $valorRecibido++;
                $sobrante--;
            }

            $consulta->execute([
                ':valorRecibido' => $valorRecibido / 100,
                ':idParticipacion' => $participante['idParticipacion']
            ]);
        }
    }

    public function obtenerFondo()
    {
        $sql = "SELECT COALESCE(SUM(aporteFondo), 0)
                AS fondoTotal
                FROM actividades";

        $consulta = $this->conexion->prepare($sql);

        $consulta->execute();

        return $consulta->fetch();
    }

    public function eliminar($idActividad)
    {
        $sql = "DELETE FROM actividades
                WHERE idActividad = :idActividad
                AND aporteFondo IS NULL";

        $consulta = $this->conexion->prepare($sql);

        $consulta->execute([
            ':idActividad' => $idActividad
        ]);

        if ($consulta->rowCount() > 0) {
            return true;
        }

        $sql = "SELECT aporteFondo FROM actividades
                WHERE idActividad = :idActividad";

        $consulta = $this->conexion->prepare($sql);

        $consulta->execute([
            ':idActividad' => $idActividad
        ]);

        $actividad = $consulta->fetch();

        if ($actividad && $actividad['aporteFondo'] !== null) {

            http_response_code(409);

            throw new Exception(
                "No se puede eliminar una actividad con recaudo distribuido"
            );
        }

        return false;
    }
} 