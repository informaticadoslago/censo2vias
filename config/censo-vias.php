<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Conexión de base de datos
    |--------------------------------------------------------------------------
    | null = conexión por defecto de la aplicación.
    */
    'connection' => env('CENSO_VIAS_CONNECTION'),

    /*
    |--------------------------------------------------------------------------
    | Codificación del fichero VIAS
    |--------------------------------------------------------------------------
    | Los ficheros del Censo Electoral del INE vienen en ISO-8859-1 (Latin-1).
    */
    'encoding' => env('CENSO_VIAS_ENCODING', 'ISO-8859-1'),

    /*
    |--------------------------------------------------------------------------
    | Diseño de registro del fichero VIAS (ancho fijo)
    |--------------------------------------------------------------------------
    | Posiciones 1-based e inclusivas [inicio, fin], según Dis_nuevo.xlsx.
    | Se leen los campos del bloque de "situación actual" (pos 48-132).
    */
    'vias_file' => [
        'record_length' => 132,
        'fields' => [
            'cpro'  => [1, 2],     // código de provincia
            'cmun'  => [3, 5],     // código de municipio
            'cvia'  => [48, 52],   // código de vía (actual)
            'tvia'  => [53, 57],   // tipo de vía (actual)
            'nvia'  => [58, 107],  // nombre de la vía (actual)
            'nviac' => [108, 132], // nombre corto de la vía (actual)
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Fichero de tipos de vía (TiposVia.csv)
    |--------------------------------------------------------------------------
    | CSV con cabecera y separador ';'. Columnas usadas:
    |   code_column        -> código del tipo (TIPO_VIA)
    |   synonym_column     -> sinónimo (SINONIMO); la fila donde SINONIMO == TIPO_VIA
    |                         se considera la descripción canónica.
    |   description_column -> descripción del tipo (DESCRIPCION)
    */
    'tipos_csv' => [
        'delimiter'          => ';',
        'code_column'        => 0,
        'synonym_column'     => 1,
        'description_column' => 2,
    ],

    /*
    |--------------------------------------------------------------------------
    | Resolución del municipio a partir de CPRO + CMUN
    |--------------------------------------------------------------------------
    | El fichero trae códigos de provincia (CPRO) y municipio (CMUN); aquí se
    | describe cómo llegar al id del municipio en la aplicación destino.
    */
    'municipio' => [
        'provincias_table'  => 'provincias',
        'provincias_id'     => 'id',
        'provincias_codigo' => 'codigo',      // = CPRO (p.ej. "01")

        'municipios_table'       => 'municipios',
        'municipios_id'          => 'id',
        'municipios_codigo'      => 'codigo',       // = CMUN (p.ej. "001")
        'municipios_provincia_fk'=> 'provincia_id', // FK a provincias
    ],

    /*
    |--------------------------------------------------------------------------
    | Tabla de tipos de vía (destino)
    |--------------------------------------------------------------------------
    | Clave natural: la columna 'codigo'. Los tipos existentes se localizan por
    | ese código (comparado sin espacios) y CONSERVAN su id.
    */
    'tipos' => [
        'table'   => 'tiposdevias',
        'columns' => [
            'codigo' => 'codigo1', // TVIA (código del tipo)
            'nombre' => 'nombre',  // DESCRIPCION de TiposVia.csv
        ],
        // Valores fijos para columnas NOT NULL sin origen en los ficheros nuevos.
        // Solo se aplican al INSERTAR tipos nuevos; los existentes no se tocan.
        'extra_defaults' => [
            'codigo2' => 'XX',
        ],
        'timestamps' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Tabla de vías (destino)
    |--------------------------------------------------------------------------
    | Clave natural: municipio + codigo. Las vías existentes se actualizan en su
    | misma fila (conservan id) y las nuevas se insertan. Nunca se duplica.
    */
    'vias' => [
        'table'   => 'vias',
        'columns' => [
            'municipio'   => 'municipio_id',  // id resuelto de CPRO+CMUN
            'codigo'      => 'codigo',         // CVIA
            'tipo'        => 'tipodevia_id',   // id del tipo de vía
            'nombre'      => 'nombre',         // NVIA
            'nombrecorto' => 'nombrecorto',    // NVIAC
        ],
        'extra_defaults' => [
            'posiciontvia' => 0,
        ],
        'timestamps'  => true,
        // Campos (claves de 'columns') que forman la clave natural.
        'natural_key' => ['municipio', 'codigo'],
    ],

];
