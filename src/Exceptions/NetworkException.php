<?php

declare(strict_types=1);

namespace Scrappy\Exceptions;

/**
 * A Scrappy API-tól nem jött HTTP-válasz: kapcsolódási hiba, időtúllépés,
 * DNS-hiba, megszakadt kapcsolat. Külön osztály, hogy a hívó osztályra
 * szűrhessen (pl. queue-jobban csendes újrapróbálás) az üzenet helyett.
 * A ScrappyException leszármazottja, így a meglévő catch-ágak változatlanul
 * elkapják. Az eredeti Guzzle-kivétel a getPrevious()-ban marad.
 * errorCode(): `network_error`, statusCode(): 0.
 */
class NetworkException extends ScrappyException
{
}
