<?php

/**
 * CRON-21: create and update refuse an empty or whitespace-only --command.
 */
class CronEmptyCommandTest extends CronTestCase {

	/** @var Cron_Command */
	private $command;

	protected function setUp(): void {
		parent::setUp();
		$this->docker_on_path();
		$this->command = new Cron_Command();
	}

	public function empty_commands() {
		return [
			'empty'      => [ '' ],
			'spaces'     => [ '   ' ],
			'whitespace' => [ " \t\n" ],
		];
	}

	/**
	 * @dataProvider empty_commands
	 */
	public function test_create_rejects_an_empty_command( $command ) {
		$this->assert_ee_error(
			function () use ( $command ) {
				$this->command->create( [ 'host' ], [ 'command' => $command, 'schedule' => '@hourly' ] );
			},
			'The cron command cannot be empty.'
		);
		$this->assertSame( [], self::cron_rows() );
	}

	/**
	 * @dataProvider empty_commands
	 */
	public function test_update_rejects_an_empty_command( $command ) {
		$id = $this->insert_cron( 'host', "sh -c 'true'", '@daily' );

		foreach ( [ [ 'command' => $command ], [ 'command' => $command, 'schedule' => '@hourly' ] ] as $assoc_args ) {
			$this->assert_ee_error(
				function () use ( $id, $assoc_args ) {
					$this->command->update( [ (string) $id ], $assoc_args );
				},
				'The cron command cannot be empty.'
			);
		}
		$this->assertSame( [ [ 'site_url' => 'host', 'user' => null, 'command' => "sh -c 'true'", 'schedule' => '@daily' ] ], self::cron_rows() );
	}

	public function test_update_still_changes_a_non_empty_command() {
		$id = $this->insert_cron( 'host', "sh -c 'true'", '@daily' );

		$this->no_ee_error(
			function () use ( $id ) {
				$this->command->update( [ (string) $id ], [ 'command' => 'date' ] );
			}
		);
		$this->assertSame( "sh -c 'date'", self::cron_rows()[0]['command'] );

		$this->command->update( [ (string) $id ], [ 'command' => '0', 'schedule' => '@hourly' ] );
		$this->assertSame( "sh -c '0'", self::cron_rows()[0]['command'] );
	}
}
