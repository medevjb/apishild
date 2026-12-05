<?php

it('reports healthy on the framework health route', function () {
    $this->get('/up')->assertOk();
});

it('does not serve a web landing page at the root', function () {
    $this->get('/')->assertNotFound();
});
