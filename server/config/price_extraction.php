<?php

/*
 * AI price recognition (App\Services\PriceExtraction).
 * The model is chosen in the admin panel (LLM task profile "price_extraction").
 */
return [
    // Needs its own worker: one part may take several minutes (see docker-compose.yml).
    'queue_connection' => env('PRICE_EXTRACTION_QUEUE_CONNECTION', 'price-extraction'),

    'max_images' => 5,
    'max_file_kb' => 10240,

    // One table sheet; it is processed in parts of rows_per_part rows.
    'max_table_rows' => 300,
    'max_table_chars' => 60000,
    'rows_per_part' => 80,

    // Screenshots: very tall ones become unreadable when scaled down, so they are refused.
    'max_image_pixels' => 25_000_000,
    'max_image_aspect' => 2.5,
    'image_long_side' => 2048,

    // Upper estimate of the input tokens of one prepared screenshot, used for reservations.
    'image_input_tokens' => 4000,
    // Used when the model profile sets no answer length.
    'default_max_output_tokens' => 8000,
    'max_rows_per_part' => 400,

    // request_timeout x 2 attempts < job_timeout < the connection's retry_after (600).
    'request_timeout' => 180,
    'job_timeout' => 420,
    // A part still "processing" after this long lost its worker.
    'stale_after_minutes' => 15,
];
