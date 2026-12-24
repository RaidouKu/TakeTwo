<?php
// Retain inactive fields for existing database rows and older API clients.
function scanCharmDefaults(): array {
 return ['charmsEnabled'=>false,'charmOffset'=>null,'charmScale'=>'1 1 1','charmDir'=>null];
}
