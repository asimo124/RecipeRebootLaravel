<?php

return [

    /*
    | The Minecraft: Java Edition release whose recipes the planner serves.
    | After changing it, run `php artisan recipes:import` for that version.
    */
    'version' => env('MINECRAFT_VERSION', '26.4'),

];
