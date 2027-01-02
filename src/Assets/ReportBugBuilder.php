<?php
declare(strict_types = 1);

namespace Slothsoft\Server\SnowGlobe\Assets;

use InvalidArgumentException;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use Psr\Http\Message\UploadedFileInterface;
use RuntimeException;
use Slothsoft\Core\Configuration\ConfigurationRequiredException;
use Slothsoft\Farah\Exception\HttpStatusException;
use Slothsoft\Farah\FarahUrl\FarahUrlArguments;
use Slothsoft\Farah\Http\StatusCode;
use Slothsoft\Farah\Kernel;
use Slothsoft\Farah\Module\Asset\AssetArgumentsInterface;
use Slothsoft\Farah\Module\Asset\AssetInterface;
use Slothsoft\Farah\Module\Executable\ExecutableStrategies;
use Slothsoft\Farah\Module\Executable\ResultBuilderStrategy\NullResultBuilder;

final class ReportBugBuilder extends AbstractBugBuilder {
    private const MAX_LOG_BYTES = 1048576;

    public function buildExecutableStrategies(AssetInterface $context, FarahUrlArguments $args, AssetArgumentsInterface $typedArgs): ExecutableStrategies {
        try {
            $request = Kernel::getCurrentRequest();
            $body = $request->getParsedBody();
            $file = $request->getUploadedFiles()['screenshot'] ?? null;
        } catch (ConfigurationRequiredException) {
            $body = $file = null;
        }
        if (! $body && $file === null) {
            return new ExecutableStrategies(new NullResultBuilder());
        }
        if (! $file instanceof UploadedFileInterface || ! is_array($body) || ! is_string($body['metadata'] ?? null)) {
            throw new HttpStatusException('Expected screenshot and metadata.', StatusCode::STATUS_BAD_REQUEST);
        }
        if (strlen($body['metadata']) > self::MAX_LOG_BYTES + 4096) {
            throw new HttpStatusException('Report metadata too large.', StatusCode::STATUS_BAD_REQUEST);
        }
        $schema = (string) $context->createUrl()->withPath('/bug-metadata-schema');
        $validator = new Validator();
        // The Farah URI is both the schema ID and a readable PHP stream.
        $validator->resolver()?->registerFile($schema, $schema);

        $metadata = json_decode($body['metadata']);
        $error = $validator->uriValidation($metadata, $schema);
        if ($error !== null) {
            $errors = (new ErrorFormatter())->format($error, multiple: false);
            $message = sprintf('Invalid report metadata at %s. %s', array_key_first($errors), reset($errors));
            throw new HttpStatusException($message, StatusCode::STATUS_BAD_REQUEST);
        }
        if (isset($metadata->logs) && strlen(json_encode($metadata->logs, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) > self::MAX_LOG_BYTES) {
            throw new HttpStatusException('Report logs exceed 1 MiB.', StatusCode::STATUS_BAD_REQUEST);
        }
        try {
            $this->createStore()->save((array) $metadata, $file);
        } catch (InvalidArgumentException $exception) {
            throw new HttpStatusException($exception->getMessage(), StatusCode::STATUS_BAD_REQUEST, $exception);
        } catch (RuntimeException $exception) {
            throw new HttpStatusException('Report storage unavailable.', 503, $exception);
        }
        return new ExecutableStrategies(new NullResultBuilder());
    }
}
