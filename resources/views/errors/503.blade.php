@include('errors.erp', [
    'codigo' => 503,
    'titulo' => 'Sistema en mantenimiento',
    'mensaje' => 'Estamos actualizando el sistema. Vuelva a intentarlo en unos minutos.',
    'recargar' => true,
])
