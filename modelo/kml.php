<?php

// Evitar que notices/warnings contaminen la salida del KML
ini_set('display_errors', '0');
error_reporting(E_ALL);
ob_start();

/** Conexion a la BD **/
require_once "conexion.php";
$objetoConexion = new Conexion();
$conexion = $objetoConexion->conectar();

$conexion->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$conexion->exec("SET NAMES 'utf8mb4'");
$conexion->exec("SET CHARACTER SET utf8mb4");

header('Content-Type: application/json; charset=utf-8');

/** Respuesta de error JSON limpia **/
function responderError($mensaje, $codigo = 400) {
    ob_clean();
    http_response_code($codigo);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(["error" => $mensaje], JSON_UNESCAPED_UNICODE);
    exit;
}

/** Escapa caracteres especiales para XML/KML **/
function xmlEscape($string) {
    if ($string === null || $string === '') {
        return '';
    }
    $string = (string)$string;

    if (!mb_check_encoding($string, 'UTF-8')) {
        $string = mb_convert_encoding($string, 'UTF-8', 'auto');
    }

    return htmlspecialchars($string, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

/** Anillo GeoJSON [[lon,lat],...] a coordenadas KML "lon,lat,0 ..." **/
function ringToKml(array $ring): string {
    return implode(' ', array_map(function ($p) {
        return $p[0] . ',' . $p[1] . ',0';
    }, $ring));
}

/** Polígono GeoJSON (anillo exterior + huecos) a KML **/
function polygonToKml(array $rings): string {
    $kml = "<Polygon>\n";
    foreach ($rings as $i => $ring) {
        $tag = ($i === 0) ? 'outerBoundaryIs' : 'innerBoundaryIs';
        $kml .= "  <$tag>\n";
        $kml .= "    <LinearRing>\n";
        $kml .= "      <coordinates>" . ringToKml($ring) . "</coordinates>\n";
        $kml .= "    </LinearRing>\n";
        $kml .= "  </$tag>\n";
    }
    return $kml . "</Polygon>\n";
}

/** Geometría GeoJSON (Polygon / MultiPolygon) a KML **/
function geojsonToKml(?string $json): string {
    $g = $json ? json_decode($json, true) : null;
    if (!$g || empty($g['coordinates']) || empty($g['type'])) {
        return '';
    }

    if ($g['type'] === 'Polygon') {
        return polygonToKml($g['coordinates']);
    }

    if ($g['type'] === 'MultiPolygon') {
        $kml = "<MultiGeometry>\n";
        foreach ($g['coordinates'] as $poly) {
            $kml .= polygonToKml($poly);
        }
        return $kml . "</MultiGeometry>\n";
    }

    error_log("Tipo de geometría no soportado: " . $g['type']);
    return '';
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    responderError("Método no permitido.", 405);
}

// Datos JSON
$json_data = file_get_contents('php://input');
$data = json_decode($json_data, true);

$clave    = $data['clave'] ?? null;
$claveDem = $data['claveDem'] ?? null;
$nombreDem = $data['nombreDem'] ?? null;

if (!$clave || !$claveDem) {
    responderError("Faltan parámetros.");
}

/** Consulta a la BD **/
$sql = "SELECT
            entidad,
            cve_demarc,
            dem_terr,
            dtto_loc,
            cve_ut,
            nombre,
            secciones,
            secciones1,
            ST_AsGeoJSON(SHAPE) AS geojson
        FROM participacion_uts
        WHERE cve_ut = :clave
          AND cve_demarc = :claveDem";

try {
    $stmt = $conexion->prepare($sql);
    $stmt->bindValue(':clave', $clave, PDO::PARAM_STR);
    $stmt->bindValue(':claveDem', (int)$claveDem, PDO::PARAM_INT);
    $stmt->execute();
    $resultados = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Error SQL KML: " . $e->getMessage());
    responderError("Error en la consulta.", 500);
}

if (!$resultados || count($resultados) === 0) {
    error_log("No se encontraron registros para cve_ut=$clave y cve_demarc=$claveDem");
    responderError("No se encontraron registros.", 404);
}

/** Generamos el contenido del KML **/
$kml  = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
$kml .= '<kml xmlns="http://www.opengis.net/kml/2.2">' . "\n";
$kml .= '<Document>' . "\n";
$kml .= '  <name>' . xmlEscape($clave) . '</name>' . "\n";

/** Estilos de color **/
$kml .= '
    <Style id="customStyle">
        <LineStyle>
            <color>ffff00aa</color>
            <width>5</width>
        </LineStyle>
        <PolyStyle>
            <color>4DFFFFFF</color>
            <fill>1</fill>
            <outline>1</outline>
        </PolyStyle>
    </Style>
';

/** Placemarks **/
$placemarks = 0;
foreach ($resultados as $row) {

    $geom = geojsonToKml($row['geojson'] ?? null);

    if (empty($geom)) {
        error_log("ERROR: No se pudo convertir geometría para " . ($row['cve_ut'] ?? ''));
        continue;
    }

    $kml .= "  <Placemark>\n";
    $kml .= "    <name>" . xmlEscape($row['nombre'] ?? '') . "</name>\n";
    $kml .= "    <styleUrl>#customStyle</styleUrl>\n";

    $kml .= "    <ExtendedData>\n";
    $kml .= "      <Data name=\"Clave Unidad Territorial\">\n";
    $kml .= "        <value>" . xmlEscape($row['cve_ut'] ?? '') . "</value>\n";
    $kml .= "      </Data>\n";
    $kml .= "      <Data name=\"Demarcación\">\n";
    $kml .= "        <value>" . xmlEscape($row['dem_terr'] ?? '') . "</value>\n";
    $kml .= "      </Data>\n";
    $kml .= "      <Data name=\"Clave Demarcación\">\n";
    $kml .= "        <value>" . xmlEscape($row['cve_demarc'] ?? '') . "</value>\n";
    $kml .= "      </Data>\n";
    $kml .= "      <Data name=\"Secciones Completas\">\n";
    $kml .= "        <value>" . xmlEscape($row['secciones'] ?? '') . "</value>\n";
    $kml .= "      </Data>\n";
    $kml .= "      <Data name=\"Secciones Parciales\">\n";
    $kml .= "        <value>" . xmlEscape($row['secciones1'] ?? '') . "</value>\n";
    $kml .= "      </Data>\n";
    $kml .= "      <Data name=\"Nombre\">\n";
    $kml .= "        <value>" . xmlEscape($row['nombre'] ?? '') . "</value>\n";
    $kml .= "      </Data>\n";
    $kml .= "      <Data name=\"Entidad\">\n";
    $kml .= "        <value>" . xmlEscape($row['entidad'] ?? '') . "</value>\n";
    $kml .= "      </Data>\n";
    $kml .= "      <Data name=\"Distrito Local\">\n";
    $kml .= "        <value>" . xmlEscape($row['dtto_loc'] ?? '') . "</value>\n";
    $kml .= "      </Data>\n";
    $kml .= "    </ExtendedData>\n";

    $kml .= $geom;
    $kml .= "  </Placemark>\n";
    $placemarks++;
}

$kml .= '</Document>' . "\n";
$kml .= '</kml>';

if ($placemarks === 0) {
    responderError("No se pudo generar la geometría.", 500);
}

/** Limpiar cualquier salida previa y enviar el archivo **/
ob_clean();
header('Content-Type: application/vnd.google-earth.kml+xml; charset=utf-8');
header('Content-Disposition: attachment; filename="territorio_' . preg_replace('/[^a-zA-Z0-9_-]/', '_', $clave) . '.kml"');

echo $kml;
exit;