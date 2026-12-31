<?php

return [
    // Opt in per source language after building nlp/curlydots-terms. Local rules take priority.
    'rust_languages' => array_values(array_filter(array_map('trim', explode(',', (string) env('LEMMATIZATION_RUST_LANGUAGES', ''))))),
];
