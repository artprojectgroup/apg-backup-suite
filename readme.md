# APG Backup Suite

**Versión:** 0.3.2 · **Requiere:** WordPress 6.6, PHP 7.4 · **Licencia:** GPL v3 o posterior

Copias de seguridad incrementales de verdad, de archivos y base de datos, a FTP, Amazon S3, Google Drive, Dropbox o una carpeta, con restaurador de emergencia.

## Descripción

**APG Backup Suite** copia solo lo que ha cambiado desde la última copia, tanto archivos como tablas de la base de datos. Por eso funciona en alojamientos que prohíben las copias completas y conserva cada punto de restauración ocupando solo los cambios. Aun así, cada copia está completa: cualquiera restaura la web entera.

### Incremental de verdad

- Archivos: solo se leen y se suben los nuevos o cambiados; la versión que sustituyen pasa al historial. Un plugin actualizado o reinstalado solo envía los archivos distintos.
- Base de datos: cada tabla se divide en bloques y solo se exportan los bloques cuya huella ha cambiado.
- Copias que se abren sin el plugin: la última está en `files/` archivo a archivo, cada tabla en su carpeta de `database/` como SQL comprimido, y las versiones anteriores en `history/` con la misma ruta.
- Los archivos que se vuelven a generar solos (estilos y scripts de Avada y WPOptimizing, registros de errores) se quedan fuera de las copias, y un botón libera lo que guardan de ellos las antiguas.
- Se conservan las últimas copias, y lo que ya no necesita ninguna copia conservada se borra del historial.
- Los archivos mayores del tamaño que elijas y las tablas que excluyas se quedan fuera.

### Ligero para la web

- Pasos cortos reanudables que se ejecutan con solo APG Backup Suite cargado (los demás plugins se quedan fuera, salvo WPOptimizing 0.4.0 o posterior, que trabaja con él).
- Las actualizaciones automáticas esperan mientras se hace una copia: una copia nunca mezcla dos versiones de un plugin.

### Destinos

- Una carpeta del servidor (útil con un NAS montado).
- FTP y FTPS (TLS explícito), con subidas reanudables y alternativa para servidores que no reanudan.
- Amazon S3, con subidas por partes.
- Google Drive y Dropbox, conectados con un clic: el plugin solo ve su propia carpeta.

### Restauración

- La web entera, toda su base de datos o ambas, como estaban en el momento de cualquier copia.
- Solo se escribe lo que difiere, y antes se hace una copia del estado actual para poder deshacer cualquier restauración.
- Restaurador de emergencia que funciona aunque WordPress no arranque, protegido con su propia clave.
- Restaurador para un alojamiento nuevo: un ZIP que se sube a un alojamiento vacío, trae WordPress, devuelve los archivos y la base de datos y escribe el wp-config.php, en la misma dirección.
- Los visitantes ven una página de mantenimiento mientras se restaura.
- Descarga cualquier copia como un ZIP que se abre sin el plugin: los archivos en tar.gz y la base de datos en SQL.

### Automático

- Una copia diaria o semanal a la hora que elijas.
- Copia de un plugin, un tema o WordPress justo antes de actualizarlo (pantallas, actualizaciones automáticas, WP-CLI y MainWP).
- Si vienes de otro plugin de copias (UpdraftPlus, WPvivid, Duplicator, Duplicator Pro, BackWPup, All-in-One WP Migration, Backuply, Akeeba Backup, BackupBuddy, My WP Backup, Snapshot, Total Upkeep, Backup Migration, Backup Guard, JetBackup, XCloner, Everest Backup, WP STAGING, Prime Mover, WP Time Capsule, BackUpWordPress o WP Database Backup), al activarlo trae sus ajustes y destinos, hace y prueba la primera copia y solo entonces lo desactiva.
- Informes por correo después de cada copia, o solo cuando algo falla.
- Primeros pasos: cuatro preguntas configuran las copias y lanzan la primera.
- Se gestiona desde MainWP con la extensión gratuita [APG Backup Suite for MainWP](https://github.com/artprojectgroup/apg-backup-suite-mainwp).
- Una pantalla de inicio con el estado de las copias de un vistazo, y la actividad de cada copia y restauración con filtros y búsqueda.
- Habilidades para la Abilities API de WordPress: los agentes de IA y los clientes MCP pueden consultar el estado y la lista de copias.
- Un texto sugerido para la política de privacidad de la web.

### Versión completa

La [versión completa](https://artprojectgroup.es/tienda/apg-backup-suite) añade más destinos (SFTP, OneDrive, Azure, WebDAV, Backblaze B2, Cloudflare R2, Wasabi y cualquier almacenamiento compatible con S3), varios destinos a la vez, cifrado, restauración de plugins, archivos, tablas o sitios de la red sueltos, migración, entornos de pruebas, redes, copias casi en tiempo real, WP-CLI y un año de soporte.

### Traducciones

- Español ([**Art Project Group**](https://artprojectgroup.es/)).
- English ([**Art Project Group**](https://artprojectgroup.com/)).

### Más información

- [Documentación en español](https://artprojectgroup.es/documentacion/apg-backup-suite) y [en inglés](https://artprojectgroup.com/documentation/apg-backup-suite).
- [Soporte técnico](https://artprojectgroup.es/tienda/soporte-tecnico) para la instalación y configuración.
- Más [plugins para WordPress](https://artprojectgroup.es/plugins-para-wordpress) y [para WooCommerce](https://artprojectgroup.es/plugins-para-woocommerce).

## Servicios externos

El plugin se conecta a estos servicios, solo para los destinos que añadas:

- **Tu destino.** Las copias van de tu web al servidor FTP, al bucket de Amazon S3 ([condiciones](https://aws.amazon.com/service-terms/), [privacidad](https://aws.amazon.com/privacy/)), a la cuenta de Google Drive ([condiciones](https://policies.google.com/terms), [privacidad](https://policies.google.com/privacy)) o a la de Dropbox ([condiciones](https://www.dropbox.com/terms), [privacidad](https://www.dropbox.com/privacy)) que elijas, y se leen de ahí para restaurarlas.
- **Servicio de conexión de Art Project Group**, en `artprojectgroup.es`, solo para Google Drive y Dropbox. Al conectar una cuenta, te lleva a Google o Dropbox para autorizar el acceso y entrega a tu web su token de renovación; después, tu web le envía ese token y su dirección para obtener un token de acceso de una hora. Nunca recibe un archivo ni una copia.
- **WordPress.org**, solo en la pantalla de Plugins, para mostrar la valoración del plugin.

## Instalación

1. Descarga `apg-backup-suite.zip` del [último lanzamiento](https://github.com/artprojectgroup/apg-backup-suite/releases/latest) y súbelo desde *Plugins → Añadir nuevo → Subir plugin*.
2. Actívalo en *Plugins*.
3. Ve a *Ajustes → APG Backup Suite*, añade un destino y haz la primera copia.

## Preguntas frecuentes

### ¿Funciona en alojamientos que prohíben los plugins de copias?

Prohíben las copias completas. **APG Backup Suite** solo copia lo que ha cambiado, archivos y tablas, y trabaja en pasos cortos que apenas cargan el servidor.

### ¿Y si WordPress no arranca?

Abre la dirección del restaurador de emergencia (*Seguridad y emergencia → Restauración de emergencia*) e introduce su clave: restaura la web sin WordPress.

### ¿Funciona en una red (multisitio)?

Esta versión es para webs individuales. La completa copia y restaura redes, también un sitio solo.

### ¿Art Project Group ve mis copias?

No. Las copias van de tu web a tu destino directamente. Con Google Drive y Dropbox, el servicio de conexión de Art Project Group solo le da a tu web sus tokens de acceso: nunca ve un archivo.

## Registro de cambios

### 0.3.2

* Nuevo: un ojo en los campos de contraseña, para ver lo que se escribe, como en la frase de paso del cifrado.
* Corregido: en las webs con muchísimas versiones antiguas de sus archivos (sobre todo con copias convertidas de otro plugin), borrar las copias antiguas y la prueba de restauración se quedaban sin memoria.
* Corregido: esa prueba podía tener esperando casi una hora a las demás webs del servidor. Ahora trabaja en pasos cortos, como el resto, y restaurar y exportar también gastan menos memoria.
* Corregido: tras una caída del servidor, un trabajo ya terminado podía retrasar las copias siguientes.

### 0.3.1

* Corregido: la copia que se hace antes de una actualización, o antes de una restauración, podía borrar otra anterior que una prueba o esa restauración aún necesitaban, y esta fallaba.

### 0.3.0

* Las copias ocupan menos en todos los destinos: un archivo con otra fecha y el mismo contenido ya no se envía ni se guarda otra vez, los listados de las copias van comprimidos y un cambio en una tabla envía un trozo más pequeño.
* Lo que las copias anteriores guardan dos veces en los destinos se borra poco a poco, después de cada copia, y sus listados se comprimen. Una versión anterior a la 0.3.0 no puede leer estas copias.
* Las copias, las pruebas y las restauraciones usan mucha menos memoria en webs con muchos archivos, y una copia escribe mucho menos en la base de datos.
* La prueba de una copia que tarda días ya no retiene las copias siguientes: les cede el paso y sigue después.
* Salud del sitio y la pantalla Inicio avisan cuando el disco del servidor está casi lleno o los archivos de trabajo del plugin ocupan demasiado.
* Las carpetas de trabajo del plugin que ya no se usan se borran solas.

### 0.2.1

* Sin cambios en la versión gratuita: solo el número, para ir a la par de la completa.

### 0.2.0

* Una tabla dañada que detiene la base de datos al leerla ya no detiene la copia ni tira la base de datos una y otra vez: no se vuelve a leer, en la copia va su última versión buena, y recibes el aviso en Inicio, en Salud del sitio y por correo.
* Corregido: una tabla con una columna llamada «k» iba en la copia sin parte de sus filas. La siguiente copia la envía entera.
* La copia previa a una actualización usa mucha menos memoria en webs con muchos archivos, y un trabajo que siempre se queda sin memoria en el mismo sitio se para en minutos, no tras una hora.

### 0.1.24

* Correos: una copia programada que sigue fallando por la misma causa avisa una vez al día, no en cada intento.

### 0.1.23

* La copia ya no consulta la caché de objetos (Redis) a mitad de una tabla: si esa conexión se perdía, cada paso podía cortarse en el mismo punto.
* Cuando un paso se corta, la actividad dice qué lo cortó de verdad (la memoria, la caché de objetos, otro plugin) y si estaba leyendo, empaquetando o enviando la tabla; el correo de fallo da esa causa.

### 0.1.22

* Al venir de otro plugin de copias: el antiguo se desactiva de verdad cuando la primera copia pasa su prueba. Hasta ahora podía darse por desactivado y seguir haciendo sus copias; esas webs se corrigen solas, una vez.
* La salud del sitio y la pantalla de inicio avisan si otro plugin también hace copias programadas, y la última copia que muestran tiene en cuenta la de antes de actualizar.
* El aviso de disco lleno ya no habla de un archivo restaurado cuando lo que falla es una copia.

### 0.1.21

* Horas de las copias programadas: la que sólo tiene pendiente borrar copias antiguas termina, en vez de ocupar el sitio hasta la noche siguiente, y el estado y el escritorio dicen cuándo sigue la que espera.

### 0.1.20

* Prueba de restauración: con muchos archivos sin subir en un destino FTP tardaba horas, con las copias esperando; ahora anota cada uno al momento, y el estado también los cuenta.

### 0.1.19

* Carga del servidor: sólo una web del mismo servidor trabaja en sus copias a la vez; las demás esperan su turno, y el estado lo dice. Las copias a mano y las de antes de actualizar no esperan.

### 0.1.18

* Copias: el paso siguiente de un trabajo ya no se pierde si WordPress ejecuta a la vez sus tareas programadas, y el aviso «could_not_set» de `apg_backup_paso` ya no llena el registro de errores.

### 0.1.17

* Destinos: cambiar la carpeta o el servidor de un destino con una copia en marcha detiene esa copia, en vez de dejar una mitad en cada carpeta e incompletas todas las siguientes.
* Prueba de restauración: lo que encuentra perdido o dañado lo vuelve a enviar la copia siguiente, que sale completa; la actividad dice qué le pasa a cada pieza.
* Prueba de restauración: un archivo que no está en el destino se anota al momento, sin horas de reintentos, y las tablas con valores de varios megas ya no se dan por dañadas.
* Correos: los avisos salen en el idioma del correo, que es el de quien lo recibe si ese usuario ha elegido uno.
* Idiomas: las webs en catalán, gallego, euskera y español de otros países muestran el plugin en español, ya no en inglés.

### 0.1.16

* Conversión de copias antiguas: las copias programadas, las que se hacen tras los cambios y las que se piden a mano ya no esperan a que termine; se aparta y sigue después.

### 0.1.15

* Actualizaciones: varias visitas a la vez, justo después de actualizar el plugin, ya no hacen que una de ellas acabe en error.

### 0.1.14

* Errores: cada trabajo que falla dice el motivo con palabras claras en todas las pantallas, en los correos y en MainWP, en lugar de un código interno o nada; la actividad añade el detalle técnico.

### 0.1.13

* Aviso del cambio desde otro plugin de copias: sus enlaces y botones salen bien colocados en todas las pantallas, también en Actualizaciones.

### 0.1.12

* Actualizaciones con copia previa: la web también sigue abierta mientras se descarga y se descomprime el paquete, y solo se cierra mientras se colocan sus archivos.

### 0.1.11

* Actualizaciones con copia previa: la web sigue abierta mientras se hace la copia y ya no se queda 10 minutos en mantenimiento si el servidor corta la petición.

### 0.1.10

* Las tareas programadas de WordPress y de otros plugins ya no vuelven a quedar vencidas mientras hay un trabajo en marcha, ni sale por ello el aviso de que no se ejecutan.
* Prueba de restauración: si el destino deja de responder un rato, se espera en vez de dar la copia por dañada.
* FTP: una subida que acaba siendo mayor que su archivo empieza de nuevo en vez de fallar siempre, y un corte de la conexión ya no hace que un archivo parezca perdido.
* El aviso de la última copia cuenta desde que terminó, no desde que empezó.

### 0.1.9

* Al venir de otro plugin de copias: los destinos que tenía desactivados llegan también, desactivados, y el aviso dice cuáles son.
* Al venir de JetBackup: un destino desactivado ya no llega activado.
* Los resultados de botones como Probar salen en el idioma de la pantalla también cuando otro plugin cambia el idioma de la petición.

### 0.1.8

* Una copia que no avanza se detiene con un error que dice el motivo, en vez de repetir el mismo paso durante días.
* Las copias cortadas en servidores sin un cron que funcione siguen con cualquier visita, o cuando MainWP pregunta por su estado.
* Avisos nuevos: las tareas programadas de WordPress no se ejecutan, o el trabajo en marcha no avanza.
* FTP: los archivos grandes llegan a los servidores que no reanudan subidas.
* Los resultados de las ventanas salen en el idioma de la pantalla.

### 0.1.7

* Probar el destino: el resultado sale en una ventana, con qué intentar cuando falla, y la tabla no se descoloca.
* FTP: ya conecta un servidor pegado como dirección o con dos puntos de más al final.

### 0.1.6

- Destinos y lista de copias: todos los botones quedan a la vista en pantallas pequeñas.
- Webs que no pueden llamarse a sí mismas: las copias ya no esperan un minuto entre pasos.
- Restaurar sin la copia previa: la pregunta y el aviso ya lo dicen.

### 0.1.5

- Restaurar en un hosting nuevo: el aviso de cada paso ya no sale dos veces.

### 0.1.4

- También se restauran las copias de la versión completa en las que se activó o se quitó el cifrado.

### 0.1.3

- Dropbox: las copias ya no se quedan paradas más de un minuto en algunos servidores.
- Una copia cuyo paso corta el servidor sigue en segundos, y la actividad dice dónde se cortó.

### 0.1.2

- Liberar espacio: se puede pedir con una copia en marcha y empieza cuando termina.
- El estado de la copia dice cuándo está esperando porque el servidor va cargado.

### 0.1.1

- Dropbox: los archivos pequeños suben varios a la vez y las copias tardan mucho menos.
- Dropbox: el avance de la copia se actualiza cada pocos segundos.

### 0.1.0

- Versión inicial.
