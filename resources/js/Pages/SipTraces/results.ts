const LABELS: Record<number, string> = {
    200: 'Contestada',
    300: 'Redirigida',
    302: 'Redirigida',
    400: 'Petición inválida',
    401: 'Sin autorización',
    402: 'Sin saldo',
    403: 'Prohibida',
    404: 'Número no existe',
    407: 'Sin autorización',
    408: 'Sin respuesta (tiempo agotado)',
    480: 'No disponible',
    481: 'Llamada inexistente',
    484: 'Número incompleto',
    486: 'Ocupado',
    487: 'Cancelada',
    488: 'Códec no aceptado',
    491: 'Petición pendiente',
    500: 'Error del servidor',
    501: 'No implementado',
    502: 'Error de pasarela',
    503: 'Servicio no disponible',
    504: 'Tiempo agotado en la pasarela',
    600: 'Ocupado en todas partes',
    603: 'Rechazada',
    604: 'Número no existe',
};

export function resultLabel(status: number | null): string {
    if (status === null) {
        return 'Sin respuesta final';
    }

    if (LABELS[status]) {
        return LABELS[status];
    }

    if (status < 300) {
        return 'Contestada';
    }

    return status < 400 ? 'Redirigida' : 'Fallida';
}
