Hola, {!! $name !!}:

Curso recomendado: {!! $course !!}
{!! $reason !!}

Ver el curso: {!! $url !!}

— Correo de {!! $company !!}, enviado con EscudoSST.
@if($unsubscribeUrl)
Si no quieres recibir más recomendaciones de cursos, date de baja aquí: {!! $unsubscribeUrl !!}
@endif
