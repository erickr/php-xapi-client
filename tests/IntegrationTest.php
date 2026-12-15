<?php

/*
 * This file is part of the xAPI package.
 *
 * (c) Christian Flothmann <christian.flothmann@xabbuh.de>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Xabbuh\XApi\Client\Tests;

use Http\Mock\Client;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Xabbuh\XApi\Client\XApiClientBuilder;
use Xabbuh\XApi\Client\XApiClientInterface;
use Xabbuh\XApi\DataFixtures\AttachmentFixtures;
use Xabbuh\XApi\DataFixtures\DocumentFixtures;
use Xabbuh\XApi\DataFixtures\StatementFixtures;
use Xabbuh\XApi\Model\Statement;
use Xabbuh\XApi\Model\StatementId;
use Xabbuh\XApi\Model\StatementResult;
use Xabbuh\XApi\Serializer\Symfony\Serializer;

/**
 * Runs the client together with the real model, serializer and PSR-7 classes.
 * Only the HTTP transport is replaced.
 */
class IntegrationTest extends TestCase
{
    /**
     * @var Client
     */
    private $httpClient;

    /**
     * @var XApiClientInterface
     */
    private $client;

    protected function setUp(): void
    {
        $factory = new Psr17Factory();
        $this->httpClient = new Client($factory);
        $this->client = (new XApiClientBuilder())
            ->setHttpClient($this->httpClient)
            ->setRequestFactory($factory)
            ->setBaseUrl('http://example.com/xapi/')
            ->setAuth('user', 'secret')
            ->build();
    }

    public static function statementProvider(): array
    {
        return [
            'minimal' => [StatementFixtures::getMinimalStatement()],
            'typical' => [StatementFixtures::getTypicalStatement()],
            'group actor' => [StatementFixtures::getStatementWithGroupActor()],
            'statement reference' => [StatementFixtures::getStatementWithStatementRef()],
            'result' => [StatementFixtures::getStatementWithResult()],
            'sub statement' => [StatementFixtures::getStatementWithSubStatement()],
            'all properties' => [StatementFixtures::getAllPropertiesStatement()],
        ];
    }

    /**
     * @dataProvider statementProvider
     */
    public function testStatementSurvivesStoringAndFetching(Statement $statement)
    {
        $this->httpClient->addResponse(new Response(204));
        $this->client->getStatementsApiClient()->storeStatement($statement);

        $request = $this->httpClient->getLastRequest();
        $body = (string) $request->getBody();

        $this->assertSame('PUT', $request->getMethod());
        $this->assertSame('/xapi/statements', $request->getUri()->getPath());
        $this->assertSame('1.0.3', $request->getHeaderLine('X-Experience-API-Version'));
        $this->assertSame('Basic '.base64_encode('user:secret'), $request->getHeaderLine('Authorization'));

        // statements with attachments are sent (and returned) as multipart/mixed
        $this->httpClient->addResponse(new Response(200, ['Content-Type' => $request->getHeaderLine('Content-Type')], $body));
        $fetched = $this->client->getStatementsApiClient()->getStatement(StatementId::fromString(StatementFixtures::DEFAULT_STATEMENT_ID));

        $this->assertTrue($statement->equals($fetched));
    }

    public static function headerSeparatorProvider(): array
    {
        return [
            'without whitespace' => [':'],
            'with whitespace' => [': '],
        ];
    }

    /**
     * @dataProvider headerSeparatorProvider
     */
    public function testRawAttachmentIsAssignedFromMultipartResponse(string $separator)
    {
        $attachment = AttachmentFixtures::getTextAttachment();
        $statement = StatementFixtures::getAllPropertiesStatement();
        $body = implode("\r\n", [
            '--abc',
            'Content-Type'.$separator.'application/json',
            '',
            Serializer::createSerializer()->serialize($statement, 'json'),
            '--abc',
            'Content-Type'.$separator.$attachment->getContentType(),
            'X-Experience-API-Hash'.$separator.$attachment->getSha2(),
            '',
            $attachment->getContent(),
            '--abc--',
            '',
        ]);
        $this->httpClient->addResponse(new Response(200, ['Content-Type' => 'multipart/mixed; boundary=abc'], $body));

        $fetched = $this->client->getStatementsApiClient()->getStatement(StatementId::fromString(StatementFixtures::DEFAULT_STATEMENT_ID));

        $this->assertCount(1, $fetched->getAttachments());
        $this->assertSame($attachment->getContent(), $fetched->getAttachments()[0]->getContent());
        $this->assertSame($attachment->getContentType(), $fetched->getAttachments()[0]->getContentType());
    }

    public function testFetchStatements()
    {
        $statement = StatementFixtures::getMinimalStatement();
        $json = sprintf('{"statements":[%s],"more":"/xapi/statements/more"}', Serializer::createSerializer()->serialize($statement, 'json'));
        $this->httpClient->addResponse(new Response(200, ['Content-Type' => 'application/json'], $json));

        $result = $this->client->getStatementsApiClient()->getStatements();

        $this->assertInstanceOf(StatementResult::class, $result);
        $this->assertCount(1, $result->getStatements());
        $this->assertTrue($statement->equals($result->getStatements()[0]));
        $this->assertSame('/xapi/statements/more', $result->getMoreUrlPath()->getValue());
    }

    public function testStateDocumentSurvivesStoringAndFetching()
    {
        $document = DocumentFixtures::getStateDocument();
        $this->httpClient->addResponse(new Response(204));
        $this->client->getStateApiClient()->createOrReplaceDocument($document);
        $json = (string) $this->httpClient->getLastRequest()->getBody();

        $this->httpClient->addResponse(new Response(200, ['Content-Type' => 'application/json'], $json));
        $fetched = $this->client->getStateApiClient()->getDocument($document->getState());

        $this->assertEquals($document->getData(), $fetched->getData());
    }
}
