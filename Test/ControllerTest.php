<?php
namespace Kanboard\Plugin\Tally\Test;

require_once __DIR__.'/TallyTestCase.php';

use JsonRPC\Response\ResponseBuilder;
use JsonRPC\Server;
use Kanboard\Api\Middleware\AuthenticationMiddleware;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Response;
use Kanboard\Plugin\Tally\Api\Procedure;
use Kanboard\Plugin\Tally\Controller\TallyController;

final class ControllerTest extends TallyTestCase
{
    /** @return array{status: int, body: string, redirect: string, success: string, failure: string} */
    private function call(string $action, array $post = [], array $get = []): array
    {
        $server = ['REQUEST_METHOD'=>$post === [] ? 'GET' : 'POST'];
        if ($post !== []) {
            $post['csrf_token'] = $this->container['token']->getCSRFToken();
            $post = array_map('strval', $post);
        }
        $this->container['request'] = new Request($this->container, $server, $get, $post, [], []);
        $out = ['status'=>0, 'body'=>'', 'redirect'=>''];
        $response = $this->createMock(Response::class);
        $response->method('html')->willReturnCallback(function ($data, $status = 200) use (&$out) {
            $out['status'] = $status;
            $out['body'] = (string)$data;
        });
        $response->method('redirect')->willReturnCallback(function ($url) use (&$out) {
            $out['status'] = 302;
            $out['redirect'] = (string)$url;
        });
        $this->container['response'] = $response;
        (new TallyController($this->container))->$action();
        $this->container['memoryCache']->flush();
        foreach (['success', 'failure'] as $type) {
            $out[$type] = $this->container['flash']->getMessage($type);
        }
        return $out;
    }

    private function decide(int $id, int $revision, string $intent, array $more = []): array
    {
        return $this->call('update', ['intent'=>$intent, 'id'=>$id, 'revision'=>$revision] + $more);
    }

    private function form(array $overrides = []): array
    {
        return $overrides + self::COST;
    }

    public function testSuccessPathsCreateKeepUndoReviewAndCancel(): void
    {
        $project = $this->project('Home');
        $created = $this->call('update', ['intent'=>'create', 'request_key'=>str_repeat('c', 32)] + $this->form());
        $id = (int)$this->container['db']->table('tally_costs')->findOneColumn('id');
        self::assertSame([302, '', ''], [$created['status'], $created['failure'], $created['success']]);
        self::assertStringEndsWith('#tally-'.$id, $created['redirect']);
        self::assertSame(1009, $this->row()['amount_minor']);

        $kept = $this->decide($id, 1, 'keep');
        self::assertSame('', $kept['failure']);
        self::assertStringContainsString('undo='.$id, $kept['redirect']);
        self::assertSame('2032-02-29', $this->row()['renewal']);
        $page = $this->call('index', [], ['undo'=>(string)$id]);
        self::assertStringContainsString('value="revert"', $page['body']);
        self::assertStringContainsString('datetime="2032-01-31"', $page['body']);
        self::assertStringNotContainsString('value="revert"', $this->call('index')['body']);

        $undone = $this->decide($id, 2, 'revert');
        self::assertSame('', $undone['failure']);
        self::assertStringNotContainsString('undo=', $undone['redirect']);
        self::assertSame(['2032-01-31', null], [$this->row()['renewal'], $this->row()['previous_renewal']]);

        $review = $this->decide($id, 3, 'review', ['destination'=>$project]);
        self::assertSame('', $review['failure']);
        self::assertStringEndsWith('#tally-'.$id, $review['redirect']);
        self::assertGreaterThan(0, $this->row()['task_id']);

        $cancelled = $this->decide($id, 4, 'cancel');
        self::assertSame('', $cancelled['failure']);
        self::assertTrue($this->row()['cancelled']);
    }

    public function testInvalidInputIsRenderedAgainWithWhatWasTyped(): void
    {
        $key = str_repeat('d', 32);
        $page = $this->call('update', ['intent'=>'create', 'request_key'=>$key]
            + $this->form(['name'=>'Gym & pool', 'amount'=>'9,99']));
        self::assertSame(200, $page['status']);
        foreach (['value="Gym &amp; pool"', 'value="9,99"', 'value="'.$key.'"', 'decimal point, not a comma'] as $text) {
            self::assertStringContainsString($text, $page['body']);
        }
        self::assertSame(0, $this->container['db']->table('tally_costs')->count());

        $id = $this->add();
        $page = $this->decide($id, 1, 'edit', $this->form(['name'=>'Renamed', 'amount'=>'ten']));
        self::assertSame(200, $page['status']);
        self::assertStringContainsString('value="Renamed"', $page['body']);
        self::assertStringContainsString('value="ten"', $page['body']);
        self::assertStringNotContainsString('decimal point, not a comma', $page['body']);
        self::assertSame('Paper club', $this->row()['name']);
    }

    public function testDoubleTapGetsANeutralMessage(): void
    {
        $id = $this->add();
        self::assertSame('', $this->decide($id, 1, 'keep')['failure']);
        $again = $this->decide($id, 1, 'keep');
        self::assertSame('', $again['failure']);
        self::assertNotSame('', $again['success']);
        self::assertStringContainsString('undo='.$id, $again['redirect']);
        self::assertSame('2032-02-29', $this->row()['renewal']);
        foreach ([[2,'cancel'], [3,'restore'], [4,'cancel'], [5,'delete']] as [$revision, $intent]) {
            self::assertSame('', $this->decide($id, $revision, $intent)['failure'], $intent);
            $again = $this->decide($id, $revision, $intent);
            self::assertSame('', $again['failure'], $intent);
            self::assertNotSame('', $again['success'], $intent);
        }
        // A decision based on an outdated page is still refused.
        $other = $this->add();
        self::assertTrue($this->model->change($other, 1, 'edit', self::COST));
        $stale = $this->decide($other, 1, 'keep');
        self::assertNotSame('', $stale['failure']);
        self::assertSame('', $stale['success']);
    }

    public function testStaleEditKeepsWhatWasTyped(): void
    {
        $id = $this->add();
        self::assertTrue($this->model->change($id, 1, 'keep'));
        $page = $this->decide($id, 1, 'edit', $this->form(['name'=>'Renamed', 'amount'=>'12.00']));
        self::assertSame(200, $page['status']);
        foreach (['value="Renamed"', 'value="12.00"', 'name="revision" value="2"', 'changed while you were editing'] as $text) {
            self::assertStringContainsString($text, $page['body']);
        }
        self::assertSame('Paper club', $this->row()['name']);
        $saved = $this->decide($id, 2, 'edit', $this->form(['name'=>'Renamed', 'amount'=>'12.00']));
        self::assertSame([302, ''], [$saved['status'], $saved['failure']]);
        self::assertSame(['Renamed', 1200], [$this->row()['name'], $this->row()['amount_minor']]);
    }

    public function testRenderedDatesFollowTheApplicationFormat(): void
    {
        $this->container['configModel']->save(['application_date_format'=>'d.m.Y']);
        $this->container['memoryCache']->flush();
        $this->add();
        $body = $this->call('index')['body'];
        self::assertStringContainsString('31.01.2032', $body);
        self::assertStringNotContainsString('Jan 31, 2032', $body);
    }

    public function testGetMyRenewalsThroughTheJsonRpcServer(): void
    {
        $this->add();
        $token = bin2hex(random_bytes(20));
        $this->container['userModel']->update(['id'=>$this->owner, 'api_access_token'=>$token]);
        $rpc = function (string $user, string $password): array {
            $_SESSION = [];
            $server = new Server(json_encode(['jsonrpc'=>'2.0', 'id'=>7, 'method'=>'getMyRenewals', 'params'=>[]]),
                ['PHP_AUTH_USER'=>$user, 'PHP_AUTH_PW'=>$password, 'REMOTE_ADDR'=>'127.0.0.1'],
                new class extends ResponseBuilder {
                    public function sendHeaders() { return $this; }
                });
            $server->getMiddlewareHandler()->withMiddleware(new AuthenticationMiddleware($this->container));
            $server->getProcedureHandler()->withObject(new Procedure($this->container));
            $this->container['api'] = $server;
            return json_decode($server->execute(), true);
        };
        foreach ([$token, 'secret-reader'] as $personal) {
            $result = $rpc('reader', $personal)['result'];
            self::assertSame(1009, $result['renewals'][0]['amount_minor']);
            self::assertArrayNotHasKey('revision', $result['renewals'][0]);
            self::assertArrayNotHasKey('previous_renewal', $result['renewals'][0]);
        }
        $application = $this->container['configModel']->get('api_token');
        self::assertNotEmpty($application);
        self::assertSame(403, $rpc('jsonrpc', $application)['error']['code']);
        self::assertSame(401, $rpc('reader', 'wrong')['error']['code']);
    }
}
