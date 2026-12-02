<?php

namespace App\Http\Controllers;

use App\Models\MensajeChat;
use App\Models\PalabraClave;
use App\Models\Propiedad;
use App\Models\ReferenciaTasacion;
use App\Models\RespuestaBot;
use App\Models\User;
use App\Models\Visita;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class ChatbotController extends Controller
{
    // Obtener una respuesta fija por su clave (ej: alquiler_pasos, compra_requisitos, contacto_info)
    public function obtenerRespuesta($clave)
    {
        $respuesta = RespuestaBot::where('clave', $clave)->first();

        if (!$respuesta) {
            return response()->json([
                'ok' => false,
                'mensaje' => 'No encontré información para esa opción.'
            ], 404);
        }

        return response()->json([
            'ok' => true,
            'titulo' => $respuesta->titulo,
            'contenido' => $respuesta->contenido
        ]);
    }

    // Buscar coincidencias cuando el usuario escribe en el teclado de BotUI
    public function buscarPorPalabra(Request $request)
    {
        $texto = mb_strtolower(trim((string) $request->input('texto', '')));
        $textoLimpio = trim(preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $texto));

        if ($textoLimpio === '') {
            return response()->json(['ok' => false, 'sugerencias' => []]);
        }

        // 1. Búsqueda directa (ideal mientras escribe letras sueltas, ej: "alq" -> "alquilar")
        $coincidencias = PalabraClave::with('respuesta')
            ->where('palabra', 'like', "%{$textoLimpio}%")
            ->get();

        // 2. Si escribió una frase (ej: "quiero alquilar", "cómo hago para alquilar"),
        //    buscamos palabras clave de la BD que aparezcan dentro de su oración
        if ($coincidencias->isEmpty()) {
            $palabrasUsuario = array_filter(
                explode(' ', $textoLimpio),
                fn($p) => mb_strlen($p) >= 3
            );

            $todas = PalabraClave::with('respuesta')->get();

            $coincidencias = $todas->filter(function ($item) use ($textoLimpio, $palabrasUsuario) {
                $claveBd = mb_strtolower(trim($item->palabra));
                $claveBdLimpia = trim(preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $claveBd));

                if ($claveBdLimpia === '') {
                    return false;
                }

                // Caso A: La palabra/frase clave de la BD está contenida en lo que escribió el usuario
                if (str_contains($textoLimpio, $claveBdLimpia)) {
                    return true;
                }

                // Caso B: Alguna palabra escrita por el usuario coincide con una palabra clave de la BD
                foreach ($palabrasUsuario as $palabra) {
                    if ($claveBdLimpia === $palabra || str_contains($claveBdLimpia, $palabra)) {
                        return true;
                    }
                }

                return false;
            })->values();
        }

        if ($coincidencias->isEmpty()) {
            return response()->json([
                'ok' => false,
                'mensaje' => 'No entendí bien tu consulta. Probá eligiendo una de las opciones del menú.'
            ]);
        }

        // Agrupamos por respuesta_id para no repetir la misma respuesta si coincidieron 2 sinónimos
        $respuestasUnicas = $coincidencias
            ->filter(fn($item) => $item->respuesta !== null)
            ->unique('respuesta_id')
            ->values();

        // Si todas las coincidencias apuntan a una única respuesta, la devolvemos directo
        if ($respuestasUnicas->count() === 1) {
            $resp = $respuestasUnicas->first()->respuesta;
            return response()->json([
                'ok' => true,
                'tipo' => 'respuesta_unica',
                'palabra' => $respuestasUnicas->first()->palabra,
                'titulo' => $resp->titulo,
                'contenido' => $resp->contenido
            ]);
        }

        // Si hay varias respuestas distintas posibles, devolvemos botones para que elija
        $sugerencias = $respuestasUnicas->map(function ($item) {
            return [
                'palabra' => $item->palabra,
                'clave' => $item->respuesta->clave,
                'titulo' => $item->respuesta->titulo,
            ];
        });

        return response()->json([
            'ok' => true,
            'tipo' => 'sugerencias',
            'sugerencias' => $sugerencias
        ]);
    }

    // Validar código de propiedad (101, 102, 103) y devolver dirección + horarios disponibles
    public function consultarPropiedad($id)
    {
        $propiedad = Propiedad::find($id);

        if (!$propiedad) {
            $codigosDisponibles = Propiedad::pluck('id')->implode(', ');
            return response()->json([
                'ok' => false,
                'mensaje' => "No encontré ninguna propiedad con el código #{$id}. Los códigos disponibles son: {$codigosDisponibles}."
            ], 404);
        }

        return response()->json([
            'ok' => true,
            'id' => $propiedad->id,
            'titulo' => $propiedad->titulo,
            'direccion' => $propiedad->direccion,
            'horarios_visita' => $propiedad->horarios_visita ?? []
        ]);
    }

    // Guardar la visita coordinada en la tabla 'visitas'
    public function agendarVisita(Request $request)
    {
        $datos = $request->validate([
            'propiedad_id' => 'required|exists:propiedades,id',
            'nombre_cliente' => 'required|string|max:100',
            'telefono_cliente' => 'required|string|max:50',
            'fecha_elegida' => 'required|string|max:100',
        ]);

        $visita = Visita::create($datos);

        return response()->json([
            'ok' => true,
            'mensaje' => "¡Listo {$visita->nombre_cliente}! Tu visita para la propiedad #{$visita->propiedad_id} quedó agendada para el {$visita->fecha_elegida}. Un asesor se va a comunicar al {$visita->telefono_cliente}."
        ]);
    }

    // Calcular tasación aproximada cuando se completa el formulario de Tasaciones
    public function calcularTasacion(Request $request)
    {
        $opRaw = mb_strtolower(trim((string) $request->input('operacion', 'venta')));
        $operacionNormalizada = str_contains($opRaw, 'alquil') ? 'alquiler' : 'venta';

        $request->merge([
            'operacion' => $operacionNormalizada,
            'zona' => trim((string) $request->input('zona', 'General')),
            'tipo_propiedad' => trim((string) $request->input('tipo_propiedad', 'Departamento')),
            'metros_cuadrados' => (float) $request->input('metros_cuadrados', 0),
        ]);

        $datos = $request->validate([
            'zona' => 'required|string|max:120',
            'tipo_propiedad' => 'required|string|max:120',
            'operacion' => 'required|in:venta,alquiler',
            'metros_cuadrados' => 'required|numeric|min:1',
        ]);

        $referencia = ReferenciaTasacion::where('zona', 'like', $datos['zona'])
            ->where('tipo_propiedad', strtolower($datos['tipo_propiedad']))
            ->where('operacion', $datos['operacion'])
            ->first();

        // Valor por defecto si la combinación exacta no está cargada en referencias_tasacion
        $valorM2 = $referencia
            ? (float) $referencia->valor_m2
            : ($datos['operacion'] === 'venta' ? 1500000 : 12000);

        $totalEstimado = $valorM2 * (float) $datos['metros_cuadrados'];

        return response()->json([
            'ok' => true,
            'zona' => $datos['zona'],
            'tipo_propiedad' => $datos['tipo_propiedad'],
            'operacion' => $datos['operacion'],
            'metros_cuadrados' => $datos['metros_cuadrados'],
            'valor_m2' => $valorM2,
            'tasacion_aproximada' => $totalEstimado,
            'tasacion_formateada' => '$ ' . number_format($totalEstimado, 0, ',', '.')
        ]);
    }

    // Traer los mensajes de una conversación (del cliente logueado o del cliente elegido por el admin)
    public function obtenerMensajesAgente($clienteId = null)
    {
        $user = Auth::user();
        $idObjetivo = ($user->rol === 'admin' && $clienteId) ? $clienteId : $user->id;

        $mensajes = MensajeChat::where('user_id', $idObjetivo)
            ->orderBy('id', 'asc')
            ->get(['id', 'emisor', 'mensaje', 'created_at']);

        return response()->json([
            'ok' => true,
            'mensajes' => $mensajes,
        ]);
    }

    // Guardar un mensaje nuevo enviado por el cliente o por el agente
    public function enviarMensajeAgente(Request $request)
    {
        $request->validate([
            'mensaje' => 'required|string|max:1000',
            'cliente_id' => 'nullable|integer|exists:users,id',
        ]);

        $user = Auth::user();
        $esAdmin = $user->rol === 'admin';
        $idObjetivo = $esAdmin ? $request->cliente_id : $user->id;

        if (!$idObjetivo) {
            return response()->json([
                'ok' => false,
                'mensaje' => 'Seleccioná un cliente primero.',
            ], 422);
        }

        $nuevo = MensajeChat::create([
            'user_id' => $idObjetivo,
            'emisor' => $esAdmin ? 'agente' : 'cliente',
            'mensaje' => trim($request->mensaje),
        ]);

        return response()->json([
            'ok' => true,
            'mensaje' => $nuevo,
        ]);
    }

    // Listar los clientes que iniciaron una conversación (solo para el admin)
    public function listarClientesChat()
    {
        $clientes = User::whereHas('mensajesChat')
            ->get(['id', 'name', 'email']);

        return response()->json([
            'ok' => true,
            'clientes' => $clientes,
        ]);
    }

    // Borrar los mensajes de la conversación al finalizar o volver al menú
    public function finalizarChatAgente(Request $request)
    {
        $user = Auth::user();
        $idObjetivo = ($user->rol === 'admin' && $request->cliente_id)
            ? $request->cliente_id
            : $user->id;

        MensajeChat::where('user_id', $idObjetivo)->delete();

        return response()->json(['ok' => true]);
    }
}