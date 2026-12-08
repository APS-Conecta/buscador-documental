# Buscador Documental

Buscador Documental: busca por palabras o por significado, incluidos escaneos y fotografías, respetando los permisos de Nextcloud.

[![Estado de CI](https://github.com/APS-Conecta/buscador-documental/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/APS-Conecta/buscador-documental/actions/workflows/ci.yml)
[![Última versión](https://img.shields.io/github/v/release/APS-Conecta/buscador-documental)](https://github.com/APS-Conecta/buscador-documental/releases/latest)
[![Licencia AGPL-3.0-or-later](https://img.shields.io/badge/licencia-AGPL--3.0--or--later-blue)](LICENSE)

![Captura de pantalla de Buscador Documental: resultados de una búsqueda por palabras](https://aps-conecta.github.io/documentation/_images/buscador-documental.png)

## Qué hace

- Lee los documentos de las carpetas que la administración incluye con `occ buscador:scope:add`: PDF, Word (`.docx`), PowerPoint (`.pptx`), Excel (`.xlsx`), OpenDocument y texto. El texto de escaneos y fotografías (PNG, JPEG y TIFF) lo reconoce con Tesseract.
- Busca en tres modos: «Exacta», «Por significado» y «Mixta». Los dos últimos usan un servidor Ollama que la administración registra con `occ buscador:profile`; sin él, la búsqueda usa las palabras exactas y lo avisa.
- Antes de mostrar un resultado, vuelve a comprobar los permisos vigentes de Nextcloud: una persona ve solo los documentos que puede abrir. La etiqueta `rag-excluded` en un archivo o en una carpeta superior borra su texto del índice.
- Agrega la pestaña «Texto reconocido» al panel lateral de Archivos y ofrece documentos en la barra de búsqueda de Nextcloud.

## Estructura

```text
.claude/                comandos del flujo de trabajo por etapas y agentes revisores
.github/                flujos de CI y de publicación de versiones
.rpiv/                  artefactos de las etapas: investigación, diseño, plan, validación y revisión
app/                    aplicación de Nextcloud: servidor en PHP, interfaz en Vue y pruebas
buscador/               plan, criterios de aceptación, arquitectura, seguridad, ADR y borradores del sitio
db/                     roles y extensiones de PostgreSQL de la pila de pruebas
docs/                   guías para agentes
spikes/                 arneses de medición y resultados de las etapas S0 a S7
tools/                  respaldo, restauración, constructor del diccionario de siglas y subida de la captura a la versión
worker/                 proceso de lectura en Python: extracción, reconocimiento de texto, fragmentos y vectores
AGENTS.md               reglas de trabajo para agentes, en inglés
CLAUDE.md               remite a AGENTS.md
LICENSE                 texto de la licencia AGPL-3.0
THIRD-PARTY-NOTICES.md  componentes de terceros y sus licencias
compose.install.yaml    pila bd-install: instala el paquete de la versión en un Nextcloud limpio
compose.yaml            pila de pruebas bd-s1: Nextcloud 34, PostgreSQL 18 y el proceso de lectura
```

## Requisitos

- Nextcloud 34, PHP 8.2 a 8.5 y PostgreSQL 18 o posterior, que declara `app/appinfo/info.xml`.
- En PostgreSQL, la extensión `unaccent` y, para la búsqueda por significado, `vector` (pgvector 0.8 o posterior); la pila de pruebas usa pgvector 0.8.7 (`compose.yaml`).
- El proceso de lectura corre en Docker con la imagen de `worker/Dockerfile`: Python 3.12, Tesseract con los idiomas español e inglés y OCRmyPDF.
- La búsqueda por significado necesita un servidor Ollama con uno de los modelos de `app/lib/Search/profiles.json`: `bge-m3:567m` o `qwen3-embedding:0.6b`.
- Para instalar a mano: `curl`, `signify-openbsd` (en otras distribuciones, `signify`), `sha256sum` y `tar`.
- Para desarrollar: Git, Docker con Compose, GNU Make, Bash y Python 3. PHP 8.2 (`app/Dockerfile.test`), Node.js 24 (`app/Dockerfile.node`) y Python 3.12 (`worker/Dockerfile`) corren dentro de contenedores.

## Instalación

Buscador Documental no forma parte de la suite: se instala aparte en un Nextcloud 34 existente, desde la última versión firmada. Antes de instalarlo sobre documentos reales, leer las condiciones de la compuerta legal A-SEC-7 y su estado en `buscador/adr/0006-default-scope-opt-in-until-counsel.md`.

Antes de activar la aplicación, crear en PostgreSQL, como superusuario, lo que exige su migración: los roles `bd_owner` y `bd_worker`, sus permisos y la extensión `unaccent`, como en `db/init/00-roles.sql` y con contraseñas propias. Después:

```bash
base=https://github.com/APS-Conecta/buscador-documental/releases/latest/download
curl -fsSL -O "$base/buscador_documental.tar.gz" -O "$base/info.xml" -O "$base/SHA256SUMS" -O "$base/SHA256SUMS.minisig"
curl -fsSL -O https://raw.githubusercontent.com/APS-Conecta/gestion-aio/main/aps/provisionador/apps.pub
signify-openbsd -V -p apps.pub -m SHA256SUMS -x SHA256SUMS.minisig
sha256sum -c SHA256SUMS
nc=/var/www/nextcloud    # la carpeta de Nextcloud
sudo tar -xzf buscador_documental.tar.gz -C "$nc/custom_apps"
sudo chown -R www-data:www-data "$nc/custom_apps/buscador_documental"
sudo -u www-data php "$nc/occ" app:enable buscador_documental
sudo -u www-data php "$nc/occ" buscador:doctor
```

La activación crea el esquema `aps_search` y la etiqueta `rag-excluded`. El secreto del proceso de lectura, su despliegue y las carpetas incluidas se configuran según la [guía de administración](https://aps-conecta.github.io/documentation/administracion/ia/buscador-documental.html).

## Inicio rápido de desarrollo

1. Clonar el repositorio y entrar en él: `git clone https://github.com/APS-Conecta/buscador-documental.git && cd buscador-documental`.
2. Correr las pruebas unitarias y de contrato de PHP: `make -C app test-unit` y `make -C app test-contract`.
3. Correr las pruebas de PHP contra PostgreSQL 18, que levantan la base de datos del proyecto `bd-s1`: `make -C app test-db` y `make -C app test-search`.
4. Correr las pruebas del proceso de lectura en Python: `make -C worker test`.
5. Correr las pruebas de JavaScript con Vitest y axe: `make -C app test-js`.
6. Construir la interfaz y probarla en un navegador contra la pila completa en `http://127.0.0.1:8191`, que deja la captura `app/dist/buscador-documental.png`: `make -C app test-e2e-ui`.
7. Borrar los contenedores, los volúmenes y la red del proyecto `bd-s1`: `make -C app clean`.

## Publicación de versiones

1. Fijar la versión nueva, por ejemplo `0.2.0`, en `app/appinfo/info.xml`:

   ```bash
   sed -i 's|<version>[^<]*</version>|<version>0.2.0</version>|' app/appinfo/info.xml
   ```

2. Fusionar el cambio en `main` por pull request.
3. Crear la etiqueta sobre `main` y subirla:

   ```bash
   git switch main && git pull
   git tag v0.2.0
   git push origin v0.2.0
   ```

4. Aprobar la ejecución que espera en el entorno `release`. `.github/workflows/release.yml` comprueba que la etiqueta sea `v` más la versión de `info.xml`, firma `SHA256SUMS` y publica `buscador_documental.tar.gz`, `info.xml`, `SHA256SUMS` y `SHA256SUMS.minisig`. Después, su trabajo `shot` corre las pruebas de navegador y adjunta la captura `buscador-documental.png` a la versión. Cada vez que un cambio llega a `main`, el mismo trabajo reemplaza esa captura en la versión publicada más reciente que no sea preliminar, sin crear etiquetas ni versiones.

## Documentación

- [Buscador Documental: diseño y contratos](https://aps-conecta.github.io/documentation/desarrollo/buscador-documental.html): las decisiones de diseño por etapa, los contratos de la API y del proceso de lectura, los modos de falla, las pruebas y los límites conocidos.
- [Guía de uso del Buscador Documental](https://aps-conecta.github.io/documentation/usuario/buscador-documental.html): buscar, filtrar, abrir resultados, ver el texto reconocido y excluir una carpeta.
- [Guía de administración del Buscador Documental](https://aps-conecta.github.io/documentation/administracion/ia/buscador-documental.html): instalar, incluir carpetas, operar, respaldar y la compuerta legal.

## Licencia

AGPL-3.0-or-later ([`LICENSE`](LICENSE)). Los componentes de terceros y sus licencias están en [`THIRD-PARTY-NOTICES.md`](THIRD-PARTY-NOTICES.md); los avisos de la organización, en el [aviso legal](https://aps-conecta.github.io/documentation/aviso.html).
