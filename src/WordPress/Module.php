<?php

namespace ADCT\ParishIntake\WordPress;

/** A feature's WordPress hook registrations, pulling its services from the Context. */
interface Module
{
    public function register(Context $context): void;
}
